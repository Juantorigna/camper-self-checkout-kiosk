<?php
/**
 * checkoutToken.php — The one-time permit that lets a guest check out.
 *
 * THE IDEA
 *   lookup.php finds the guest and prices the stay. If NOTHING is due, it also
 *   hands the kiosk a random "checkout token". checkout.php (a later step) will
 *   accept ONLY such a token, not a plate + key typed by the client. So the
 *   only road to the barrier is: a successful lookup, then one checkout.
 *
 * WHAT THE TOKEN IS
 *   32 random bytes from random_bytes() (the operating system's secure random
 *   source), written as 64 hex characters. 256 random bits cannot be guessed.
 *
 * WHAT THE DATABASE STORES
 *   Only sha256(token), never the token. A leaked database or backup then
 *   contains nothing that works as a permit (same reasoning as KIOSK_SECRET_HASH
 *   in auth.php; a fast hash is right because the input is 256 random bits).
 *   Each row also holds the guest it is bound to (registration_id), when it
 *   expires (expires_at) and when it was spent (used_at, NULL = unused).
 *
 * WHY THE DATABASE CLOCK
 *   Times are Unix seconds from UNIX_TIMESTAMP() inside the SQL, so PHP's
 *   clock and time zone play no part (same choice as ratelimit.php).
 *
 * HOUSEKEEPING (no cron job needed)
 *   Each time a token is issued, this file first
 *     1. deletes rows that expired more than CHECKOUT_TOKEN_KEEP_SECONDS ago
 *        (recently expired rows stay for a while as a trail for the audit
 *        log, item 9), and
 *     2. deletes this guest's earlier UNUSED tokens, so a guest never has two
 *        live permits and the table holds at most one live row per guest.
 *   A failure in these two clean-ups is logged and ignored: housekeeping must
 *   never stop a guest from checking out. A failure of the INSERT itself is
 *   thrown: without a stored token the guest could not check out later.
 *
 * SPENDING A TOKEN (checkout.php)
 *   checkout_token_claim() runs INSIDE the checkout transaction. It locks the
 *   token's row (SELECT ... FOR UPDATE), checks it, and sets used_at in the same
 *   transaction. Consequences:
 *     - two simultaneous requests with one token: the second waits for the lock,
 *       then sees used_at set and is refused (one barrier opening, never two);
 *     - if anything later fails (balance due, Shelly down, DB error) the
 *       transaction is rolled back, and so is used_at: the guest can try again
 *       until the token expires;
 *     - after a COMMIT the token is spent for good.
 *   Only one edge is not covered, the one already documented in checkout.php:
 *   the barrier opened but COMMIT failed. Then used_at is not saved either.
 *
 * The table is created by dev/checkout-token.sql.
 */

declare(strict_types=1);

const CHECKOUT_TOKEN_TTL_SECONDS  = 180;    /* how long a token stays valid (about 3 min)   */
const CHECKOUT_TOKEN_KEEP_SECONDS = 3600;   /* how long after expiry the row is kept        */

/** Hash that is stored and compared. Hex, 64 characters, lowercase. */
function checkout_token_hash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Creates, stores and returns a new token for one registration.
 *
 * @return string  the readable token (64 hex characters): send it to the
 *                 browser once, it cannot be recovered from the database
 * @throws PDOException  table missing or database error (callers answer 500)
 */
function checkout_token_issue(PDO $pdo, int $registrationId): string
{
    /* 1 + 2: housekeeping. Never allowed to block the guest. */
    try {
        $pdo->prepare('DELETE FROM `checkout_token` WHERE `expires_at` < UNIX_TIMESTAMP() - :keep')
            ->execute([':keep' => CHECKOUT_TOKEN_KEEP_SECONDS]);

        $pdo->prepare('DELETE FROM `checkout_token` WHERE `registration_id` = :id AND `used_at` IS NULL')
            ->execute([':id' => $registrationId]);
    } catch (PDOException $e) {
        error_log('[checkoutToken] housekeeping failed (ignored): ' . $e->getMessage());
    }

    /* The new token. random_bytes() throws if the system has no secure source. */
    $token = bin2hex(random_bytes(32));

    $pdo->prepare('
        INSERT INTO `checkout_token` (`token_hash`, `registration_id`, `expires_at`, `used_at`)
        VALUES (:hash, :id, UNIX_TIMESTAMP() + :ttl, NULL)
    ')->execute([
        ':hash' => checkout_token_hash($token),
        ':id'   => $registrationId,
        ':ttl'  => CHECKOUT_TOKEN_TTL_SECONDS,
    ]);

    return $token;
}

/** True if $token has the shape of a token we issue: exactly 64 lowercase hex characters. */
function checkout_token_well_formed(string $token): bool
{
    return (bool) preg_match('/^[0-9a-f]{64}$/', $token);
}

/**
 * Validates a token and marks it used. MUST be called inside a transaction.
 *
 * The caller learns WHY it was refused only to write it to the log; the browser
 * gets one generic answer, so a probing client learns nothing about which
 * tokens exist.
 *
 * @return array{registration_id: int}|array{error: string}
 *         error is one of: unknown, used, expired
 * @throws LogicException  called outside a transaction (the lock would be useless)
 * @throws PDOException    database error
 */
function checkout_token_claim(PDO $pdo, string $token): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('checkout_token_claim() needs an open transaction');
    }

    /* FOR UPDATE: lock this row until COMMIT/ROLLBACK. UNIX_TIMESTAMP() is read
       in the same statement, so "expired" is judged by the database clock. */
    $q = $pdo->prepare('
        SELECT `registration_id`, `expires_at`, `used_at`, UNIX_TIMESTAMP() AS now_ts
          FROM `checkout_token`
         WHERE `token_hash` = :hash
         FOR UPDATE
    ');
    $q->execute([':hash' => checkout_token_hash($token)]);
    $row = $q->fetch();

    if ($row === false)                          { return ['error' => 'unknown']; }
    if ($row['used_at'] !== null)                { return ['error' => 'used']; }
    if ((int) $row['expires_at'] <= (int) $row['now_ts']) { return ['error' => 'expired']; }

    $mark = $pdo->prepare('UPDATE `checkout_token` SET `used_at` = UNIX_TIMESTAMP()
                            WHERE `token_hash` = :hash AND `used_at` IS NULL');
    $mark->execute([':hash' => checkout_token_hash($token)]);
    if ($mark->rowCount() !== 1) {
        return ['error' => 'used'];              /* lost a race despite the lock: refuse */
    }

    return ['registration_id' => (int) $row['registration_id']];
}
