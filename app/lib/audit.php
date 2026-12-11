<?php
/**
 * audit.php — The audit log: one row per security-relevant event.
 *
 * WHAT IT IS FOR
 *   Answering, afterwards and without the host's error log: "was this guest
 *   checked out at 14:03?", "did the barrier ever open without a checkout?",
 *   "were there wrong guesses last night?". It is a record, not an alarm
 *   (alerts are planned for a later version).
 *
 * WHAT IT NEVER HOLDS
 *   Names, plates, keys, tokens, amounts. A guest is the internal id; a plate
 *   is only a keyed hash (see audit_plate_hash()); `detail` is a short code
 *   such as "token_used", cut to 120 characters.
 *
 * EVENTS
 *   lookup_ok            guest found, bill shown      (detail: token issued or not)
 *   lookup_miss          wrong plate + key            throttled
 *   rate_limited         429 given                    throttled
 *   auth_failed          wrong or missing X-Kiosk-Key throttled
 *   origin_refused       foreign Origin header        throttled
 *   checkout_ok          guest moved, barrier opened  (written AFTER the COMMIT, see below)
 *   checkout_refused     token unknown/used/expired, guest gone, balance due
 *   checkout_error       database or configuration error during checkout
 *   barrier_failed       Shelly did not open
 *   barrier_open_commit_failed   the one needing a human: barrier open, row not moved
 *
 * THROTTLING (why "refusal" events are merged)
 *   An auth failure happens BEFORE the database is opened, and anyone on the
 *   internet can cause one. If each wrote a row, an outsider could fill the table
 *   and load the database. So the events marked "throttled" are merged: the
 *   first one in a minute from an IP inserts a row, the next ones in that minute
 *   only add 1 to its `n`. Success and barrier events are never merged.
 *
 * NEVER BREAKS A REQUEST
 *   audit_write() catches every database error and logs it to the PHP error log.
 *   A guest is never refused because the audit table has a problem.
 *
 * WHY checkout_ok IS WRITTEN AFTER THE COMMIT, NOT INSIDE THE TRANSACTION
 *   checkout.php opens the barrier BEFORE it commits (the database changes can
 *   still be undone, the barrier cannot). A database error during an audit
 *   INSERT inside that transaction could roll everything back after the barrier
 *   is already open. Written after the COMMIT, the worst a failing audit write
 *   can do is leave one row missing (logged to the PHP error log); the `usciti`
 *   row remains as the record of the checkout.
 *
 * RETENTION
 *   Rows older than AUDIT_RETENTION_DAYS are deleted whenever a checkout_ok is
 *   written (a few times a day, so no cron job is needed).
 *
 * The table is created by dev/audit-log.sql.
 */

declare(strict_types=1);

const AUDIT_RETENTION_DAYS   = 90;
const AUDIT_MERGE_WINDOW_SEC = 60;
const AUDIT_DETAIL_MAX       = 120;

/** Events that are merged per IP per minute (see THROTTLING above). */
const AUDIT_THROTTLED_EVENTS = ['lookup_miss', 'rate_limited', 'auth_failed', 'origin_refused'];

/**
 * Keyed hash of a plate, or null when no secret is configured.
 *
 * WHY A KEY: a plate has a few billion possible values. A plain SHA-256 of a
 * plate could be reversed by hashing every possible plate. HMAC-SHA256 with a
 * secret can only be reproduced by someone who also knows the secret. Same
 * plate = same hash, so repeated attempts on one plate are still visible.
 *
 * The secret is AUDIT_PEPPER from db.env, or KIOSK_SECRET_HASH as a fallback
 * (it is already secret). With neither, the hash is null: never store an
 * unkeyed one.
 *
 * @param array<string,string> $env
 */
function audit_plate_hash(array $env, string $plate): ?string
{
    $pepper = (string) ($env['AUDIT_PEPPER'] ?? ($env['KIOSK_SECRET_HASH'] ?? ''));
    if ($pepper === '' || $plate === '') {
        return null;
    }
    return hash_hmac('sha256', $plate, $pepper);
}

/**
 * Writes one audit row. Never throws, never stops the request.
 *
 * @param array<string,string> $env
 * @param array{registration_id?: ?int, plate?: ?string, detail?: ?string, ip?: ?string} $ctx
 *        plate is hashed here and never stored; ip defaults to REMOTE_ADDR.
 * @return bool  true if a row was written or merged (tests use this)
 */
function audit_write(PDO $pdo, array $env, string $event, string $result, array $ctx = []): bool
{
    try {
        $ip     = substr((string) ($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45);
        $detail = isset($ctx['detail']) ? mb_substr((string) $ctx['detail'], 0, AUDIT_DETAIL_MAX, 'UTF-8') : null;
        $hash   = isset($ctx['plate']) && $ctx['plate'] !== '' ? audit_plate_hash($env, (string) $ctx['plate']) : null;
        $regId  = $ctx['registration_id'] ?? null;

        if (in_array($event, AUDIT_THROTTLED_EVENTS, true)) {
            /* Same event, same IP, still inside the merge window: count it. */
            $merge = $pdo->prepare('
                UPDATE `audit_log` SET `n` = `n` + 1
                 WHERE `event` = :event AND `ip` = :ip
                   AND `ts` >= UNIX_TIMESTAMP() - :window
                 ORDER BY `ts` DESC LIMIT 1
            ');
            $merge->execute([':event' => $event, ':ip' => $ip, ':window' => AUDIT_MERGE_WINDOW_SEC]);
            if ($merge->rowCount() === 1) {
                return true;
            }
        }

        $pdo->prepare('
            INSERT INTO `audit_log` (`ts`, `event`, `ip`, `registration_id`, `plate_hash`, `result`, `detail`)
            VALUES (UNIX_TIMESTAMP(), :event, :ip, :reg, :hash, :result, :detail)
        ')->execute([
            ':event' => $event, ':ip' => $ip, ':reg' => $regId,
            ':hash' => $hash, ':result' => $result, ':detail' => $detail,
        ]);

        if ($event === 'checkout_ok') {
            $pdo->prepare('DELETE FROM `audit_log` WHERE `ts` < UNIX_TIMESTAMP() - :keep')
                ->execute([':keep' => AUDIT_RETENTION_DAYS * 86400]);
        }
        return true;

    } catch (Throwable $e) {
        error_log('[audit] could not write "' . $event . '" (ignored): ' . $e->getMessage());
        return false;
    }
}

/**
 * Records a refusal that happens BEFORE the endpoint has a database connection
 * (wrong kiosk key, foreign Origin): opens one itself, writes, closes.
 *
 * Never throws and never changes the response the caller is about to send. If the
 * database is unreachable it gives up after the connect timeout (5 s, see
 * connect_db) and logs. Also does nothing if the connection helper is not loaded
 * (the pure-function unit tests).
 *
 * @param array<string,string> $env
 */
function audit_refusal(array $env, string $event, string $detail): void
{
    if (!function_exists('connect_db')) {
        return;
    }
    try {
        audit_write(connect_db($env), $env, $event, 'refused', ['detail' => $detail]);
    } catch (Throwable $e) {
        error_log('[audit] could not record "' . $event . '" (ignored): ' . $e->getMessage());
    }
}
