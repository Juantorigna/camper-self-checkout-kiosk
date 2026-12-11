<?php
/**
 * checkout.php — Check the guest out and open the exit barrier.
 *
 * POST JSON: { "checkout_token": "<64 hex characters from lookup.php>" }
 * Success:   200 { "ok": true }
 * Failure:   { "ok": false, "error": "<code>" } with
 *              400 invalid_input     no token, or not 64 lowercase hex characters
 *              403 invalid_token     unknown, already used or expired token, or the
 *                                    guest it was issued for is no longer registered
 *                                    (the real reason is only in the PHP error log)
 *              409 payment_required  balance due, or the bill cannot be worked out
 *              502 barrier_failed    the Shelly call failed (nothing was changed)
 *              500 server_error      configuration or database problem
 *
 * The client no longer sends plate and key. It can only present the permit that
 * lookup.php issued after a successful lookup with nothing due (checkoutToken.php),
 * so a direct call to this endpoint cannot choose WHICH guest to check out.
 *
 * WHAT HAPPENS, IN ONE DATABASE TRANSACTION
 *   A transaction groups several SQL statements so that they either ALL take
 *   effect (COMMIT) or NONE does (ROLLBACK).
 *
 *     1. BEGIN
 *     2. Claim the token       SELECT … FOR UPDATE on the token row, check it is
 *                              unused and not expired, set used_at. Then find the
 *                              guest it is bound to and LOCK that row too. A
 *                              second request waits here, then finds the token
 *                              used.
 *     3. Re-compute the bill   with the same compute_bill() lookup.php uses.
 *                              Refuse if anything is due. The browser is not
 *                              trusted: the "Confirm" button only hides the path.
 *     4. INSERT INTO usciti    copy the row, set the departure time and the
 *                              total charge.
 *     5. DELETE FROM registrati
 *     6. Shelly: open the barrier.   If this fails → ROLLBACK, the guest stays
 *                              registered and nothing is moved.
 *     7. COMMIT
 *
 *   Step 6 comes last on purpose: the database changes can still be undone, a
 *   barrier that has already opened cannot.
 *
 *   Known edge case: Shelly succeeded (barrier is open) but COMMIT then fails.
 *   The guest drives out, the row stays in `registrati`. This is logged with the
 *   marker "CRITICAL" so reception can move the row by hand.
 *
 * Security: same as lookup.php (prepared statements, sanitised input, generic
 * error messages to the browser, real cause only in the PHP error log).
 * Kiosk authentication: auth.php (X-Kiosk-Key). Content-Type/Origin/size: http.php.
 * No rate limiting here: the only thing to guess is a 256-bit token, which is
 * infeasible. The plate + key guessing limit lives in lookup.php, where a plate
 * and key are still typed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/pricing.php';
require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/backendGate.php';
require_once __DIR__ . '/../lib/registration.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/checkoutToken.php';
require_once __DIR__ . '/../lib/shelly.php';
require_once __DIR__ . '/../lib/audit.php';

/* "Now" and every DB datetime are interpreted in the camp's timezone (see lookup.php). */
$campTz = new DateTimeZone('Europe/Rome');

api_bootstrap();

/* ── Config + input ────────────────────────────────────────── */
try {
    $env = load_env();
} catch (RuntimeException $e) {
    error_log('[checkout.php] ' . $e->getMessage());
    json_response(500, ['ok' => false, 'error' => 'server_error']);
}

/* Is this request from our kiosk? (401 otherwise, before the body is read) */
require_kiosk_auth($env);
require_allowed_origin($env);

$input = read_json_input();
$token = isset($input['checkout_token']) && is_string($input['checkout_token']) ? $input['checkout_token'] : '';

if (!checkout_token_well_formed($token)) {
    json_response(400, ['ok' => false, 'error' => 'invalid_input']);
}

/* ── Database ──────────────────────────────────────────────── */
try {
    $pdo = connect_db($env);
} catch (Throwable $e) {
    error_log('[checkout.php] DB connection failed: ' . $e->getMessage());
    json_response(500, ['ok' => false, 'error' => 'server_error']);
}

/* ── Transaction ───────────────────────────────────────────── */
$barrierOpened = false;
$reg           = null;   /* set once the guest is found; used by the log lines below */

try {
    $pdo->beginTransaction();

    /* 2. Spend the token (locks its row), then find + lock the guest it is bound to.
          Every refusal rolls back, so used_at is never left set by a failed attempt. */
    $claim = checkout_token_claim($pdo, $token);
    if (isset($claim['error'])) {
        $pdo->rollBack();
        error_log('[checkout.php] Refused: token ' . $claim['error']);
        audit_write($pdo, $env, 'checkout_refused', 'refused', ['detail' => 'token_' . $claim['error']]);
        json_response(403, ['ok' => false, 'error' => 'invalid_token']);
    }

    $reg = find_active_registration_by_id($pdo, $claim['registration_id'], true);
    if ($reg === null) {
        $pdo->rollBack();
        error_log('[checkout.php] Refused: no active registration ' . $claim['registration_id'] . ' for a valid token');
        audit_write($pdo, $env, 'checkout_refused', 'refused',
                    ['registration_id' => $claim['registration_id'], 'detail' => 'guest_gone']);
        json_response(403, ['ok' => false, 'error' => 'invalid_token']);
    }

    /* 3. Re-verify the bill on the server */
    $now  = new DateTimeImmutable('now', $campTz);
    $bill = compute_bill($reg, $now, $campTz);

    if (!$bill['complete'] || $bill['due_cents'] > 0) {
        $pdo->rollBack();
        error_log('[checkout.php] Refused: balance due or bill incomplete for registration ' . $reg['id_registrato']);
        audit_write($pdo, $env, 'checkout_refused', 'refused', [
            'registration_id' => (int) $reg['id_registrato'],
            'plate'           => sanitize_plate((string) $reg['Plate']),
            'detail'          => $bill['complete'] ? 'balance_due' : 'bill_incomplete',
        ]);
        json_response(409, ['ok' => false, 'error' => 'payment_required']);
    }

    /* 4. Copy into usciti.
          Columns are listed explicitly: usciti has two extra columns and its own id.
          Values set here, not copied:
            Departure DateTime = now (camp time, passed as a parameter so it matches the bill)
            Total Charge       = server-computed total (euros, 2 decimals)
            Entry Timestamp    = now, the same value as Departure DateTime. Despite its
                                 name, the management app writes the moment of the move into
                                 `usciti` here and shows it in its "Uscita" column (confirmed
                                 on rows it moved itself: Entry Timestamp = Departure DateTime).
            Payment Method     = NULL (nothing is paid at the kiosk)
          Everything else, including Paid / Amount / AmountAdvance, is copied unchanged. */
    $insert = $pdo->prepare('
        INSERT INTO `usciti`
          (`Registration Code`,`Name`,`Nationality`,`Telefono`,`Mail`,`Quanti`,`Category`,
           `Caravan Confirmation`,`Lunghezza`,`Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Notes`,
           `Paid`,`Amount`,`PaidInAdvance`,`AmountAdvance`,`Has Car`,`Arrival DateTime`,
           `Departure DateTime`,`Total Charge`,`Timestamp`,`Data Consent`,`Mail Sent`,`Today Mail`,
           `Active`,`Entry Timestamp`,`Payment Method`)
        SELECT
           `Registration Code`,`Name`,`Nationality`,`Telefono`,`Mail`,`Quanti`,`Category`,
           `Caravan Confirmation`,`Lunghezza`,`Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Notes`,
           `Paid`,`Amount`,`PaidInAdvance`,`AmountAdvance`,`Has Car`,`Arrival DateTime`,
           :departure,:total,`Timestamp`,`Data Consent`,`Mail Sent`,`Today Mail`,
           `Active`,:entry,NULL
          FROM `registrati`
         WHERE `id_registrato` = :id
    ');
    $insert->execute([
        ':departure' => $now->format('Y-m-d H:i:s'),
        ':entry'     => $now->format('Y-m-d H:i:s'),   /* second name: one named parameter cannot be reused */
        ':total'    => number_format($bill['total_cents'] / 100, 2, '.', ''),
        ':id'        => $reg['id_registrato'],
    ]);
    if ($insert->rowCount() !== 1) {
        throw new RuntimeException('INSERT into usciti affected ' . $insert->rowCount() . ' rows');
    }

    /* 5. Remove from registrati */
    $delete = $pdo->prepare('DELETE FROM `registrati` WHERE `id_registrato` = :id');
    $delete->execute([':id' => $reg['id_registrato']]);
    if ($delete->rowCount() !== 1) {
        throw new RuntimeException('DELETE from registrati affected ' . $delete->rowCount() . ' rows');
    }

    /* 6. Open the barrier. Throws on any failure → caught below → ROLLBACK. */
    shelly_open_barrier($env);
    $barrierOpened = true;

    /* 7. Commit */
    $pdo->commit();

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $auditCtx = [
        'registration_id' => isset($reg['id_registrato']) ? (int) $reg['id_registrato'] : null,
        'plate'           => isset($reg['Plate']) ? sanitize_plate((string) $reg['Plate']) : null,
    ];

    if ($barrierOpened) {
        /* The barrier is open but the move was not saved. Reception must fix the row. */
        error_log('[checkout.php] CRITICAL: barrier opened but DB commit failed for registration '
                . ($reg['id_registrato'] ?? '?') . ': ' . $e->getMessage());
        audit_write($pdo, $env, 'barrier_open_commit_failed', 'error', $auditCtx + ['detail' => 'commit_failed']);
        /* The guest is already leaving: report success. */
        json_response(200, ['ok' => true]);
    }

    error_log('[checkout.php] Checkout failed (nothing changed): ' . $e->getMessage());

    /* Tell a Shelly problem apart from a database problem — the browser only gets a code. */
    $isBarrier = $e instanceof ShellyException;
    audit_write($pdo, $env, $isBarrier ? 'barrier_failed' : 'checkout_error', 'error',
                $auditCtx + ['detail' => $isBarrier ? 'shelly' : get_class($e)]);
    json_response($isBarrier ? 502 : 500, [
        'ok'    => false,
        'error' => $isBarrier ? 'barrier_failed' : 'server_error',
    ]);
}

/* After the COMMIT on purpose (see audit.php): a failing audit write cannot undo a checkout. */
audit_write($pdo, $env, 'checkout_ok', 'ok', [
    'registration_id' => (int) $reg['id_registrato'],
    'plate'           => sanitize_plate((string) $reg['Plate']),
    'detail'          => 'barrier_opened',
]);
error_log('[checkout.php] Checkout done: registration ' . $reg['id_registrato'] . ' moved to usciti, barrier opened.');
json_response(200, ['ok' => true]);
