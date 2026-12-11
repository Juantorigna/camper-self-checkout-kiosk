<?php
/**
 * lookup.php — Kiosk Registration Lookup API
 *
 * POST JSON: { "plate": "AB123CD", "key_number": "17" }
 *
 * Finds the active guest matching the given license plate (case-insensitive,
 * spaces/dashes in the stored plate ignored) and key number, prices the stay
 * on the server and returns only the fields the kiosk screen shows.
 *
 * Shared code (app/lib/):
 *   http.php          headers, POST-only, JSON only, size cap, Origin check
 *   backendGate.php   db.env + PDO connection
 *   auth.php          X-Kiosk-Key check (401 for anyone but the kiosk)
 *   ratelimit.php     token bucket for wrong plate + key guesses (429)
 *   registration.php  input sanitising + THE query that finds the guest
 *                     (checkout.php uses the same one)
 *   pricing.php       compute_bill()
 *   audit.php         one row per security event (no personal data)
 *   kioskView.php     allow-lists: the only fields sent to the browser (item 7)
 *   checkoutToken.php one-time permit for checkout, issued only when nothing is due
 *
 * Security:
 *   - PDO prepared statements (parameterised queries)
 *   - Plate: A-Z 0-9 only, max 20 chars. Key: 0-9 only, max 3 chars
 *   - All output JSON-encoded (no raw echo of user input)
 *   - Security headers set on every response
 *   - Same-origin only: no CORS headers are sent
 *   - Rate limiting: ratelimit.php, one shared bucket for wrong guesses
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/pricing.php';
require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/backendGate.php';
require_once __DIR__ . '/../lib/registration.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/ratelimit.php';
require_once __DIR__ . '/../lib/checkoutToken.php';
require_once __DIR__ . '/../lib/kioskView.php';
require_once __DIR__ . '/../lib/audit.php';

/* Every DB datetime and "now" is interpreted in the camp's timezone, so the
   stay length does not depend on the server's or the tablet's clock zone. */
$campTz = new DateTimeZone('Europe/Rome');

api_bootstrap();

/* ── Config ────────────────────────────────────────────────── */
try {
    $env = load_env();
} catch (RuntimeException $e) {
    error_log('[lookup.php] ' . $e->getMessage());
    json_response(500, ['error' => 'Server configuration error']);
}

/* ── Is this request from our kiosk? (401 otherwise, before anything else) ── */
require_kiosk_auth($env);
require_allowed_origin($env);

/* ── Read and validate input ───────────────────────────────── */
$input = read_json_input();

$plate = sanitize_plate(isset($input['plate'])      ? (string) $input['plate']      : '');
if ($plate === '') {
    json_response(400, ['found' => false, 'error' => 'Invalid license plate']);
}

$key = sanitize_key(isset($input['key_number']) ? (string) $input['key_number'] : '');
if ($key === '') {
    json_response(400, ['found' => false, 'error' => 'Invalid key number']);
}

/* ── Database connection ───────────────────────────────────── */
try {
    $pdo = connect_db($env);
} catch (PDOException $e) {
    /* Must come BEFORE RuntimeException: PDOException extends RuntimeException, so with the
       order reversed a refused connection was reported as "Server configuration error"
       (seen on the host 2026-12-01). */
    error_log('[lookup.php] DB connection failed: ' . $e->getMessage());
    json_response(500, ['error' => 'Database connection error']);
} catch (RuntimeException $e) {
    /* Incomplete credentials in db.env */
    error_log('[lookup.php] ' . $e->getMessage());
    json_response(500, ['error' => 'Server configuration error']);
}

/* ── Find the registration ─────────────────────────────────── */
try {
    /* Take a token BEFORE looking: a wrong guess keeps it spent, a hit returns it. */
    $limit = rate_limit_take($pdo);
    if (!$limit['allowed']) {
        error_log('[lookup.php] rate limit reached, retry in ' . $limit['retry_after'] . ' s');
        audit_write($pdo, $env, 'rate_limited', 'refused', ['plate' => $plate, 'detail' => 'lookup']);
        rate_limit_deny($limit, ['found' => false, 'error' => 'Too many attempts']);
    }

    $registration = find_active_registration($pdo, $plate, $key);

    if ($registration !== null) {
        rate_limit_refund($pdo);
    }
} catch (PDOException $e) {
    error_log('[lookup.php] Query failed: ' . $e->getMessage());
    json_response(500, ['error' => 'Database query error']);
}

if ($registration === null) {
    audit_write($pdo, $env, 'lookup_miss', 'refused', ['plate' => $plate]);
    json_response(404, [
        'found' => false,
        'error' => 'No active registration found for this plate and key number',
    ]);
}

/* Price the stay on the server. "Now" is the departure moment shown to the guest. */
$now  = new DateTimeImmutable('now', $campTz);
$bill = compute_bill($registration, $now, $campTz);

/* One-time checkout permit (checkoutToken.php), ONLY for a guest who owes nothing
   and whose bill could be worked out. With a balance due the field is null:
   there is nothing the kiosk could present to checkout.php. */
$checkoutToken = null;
if ($bill['complete'] && $bill['due_cents'] === 0) {
    try {
        $checkoutToken = checkout_token_issue($pdo, (int) $registration['id_registrato']);
    } catch (Throwable $e) {
        /* Table missing, DB error or no secure random source: fail closed. */
        error_log('[lookup.php] Could not issue checkout token: ' . $e->getMessage());
        json_response(500, ['error' => 'Server error']);
    }
}

audit_write($pdo, $env, 'lookup_ok', 'ok', [
    'registration_id' => (int) $registration['id_registrato'],
    'plate'           => $plate,
    'detail'          => $checkoutToken !== null ? 'token_issued'
                       : ($bill['complete'] ? 'balance_due' : 'bill_incomplete'),
]);

/* ISO 8601 with offset (e.g. 2026-09-30T15:42:00+02:00) is unambiguous for
   the browser's Date parser, unlike the naive "YYYY-MM-DD HH:MM:SS" of MySQL. */
$arrivalIso = $registration['Arrival DateTime']
    ? (new DateTimeImmutable((string) $registration['Arrival DateTime'], $campTz))->format(DATE_ATOM)
    : null;

/* Data minimisation (kioskView.php): the browser gets exactly the fields the
   screen displays. The internal id, the registration code and the Amount columns
   stay on the server; the paid TOTAL is in the bill. */
json_response(200, [
    'found'        => true,
    'registration' => kiosk_registration_view($registration, $arrivalIso, $now->format(DATE_ATOM)),
    /* Amounts in integer cents; the browser only formats them. */
    'bill'         => kiosk_bill_view($bill),
    /* 64 hex characters, or null while a balance is due. Shown to the browser once. */
    'checkout_token' => $checkoutToken,
]);
