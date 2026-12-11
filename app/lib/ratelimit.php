<?php
/**
 * ratelimit.php — Limits how many WRONG plate + key guesses the kiosk accepts.
 *
 * THE THREAT
 *   The key has 3 digits (1 000 values) and a plate can be read off a vehicle.
 *   Without a limit, a script that holds the kiosk secret (or a person at the
 *   kiosk) could try every key in minutes and read a guest's data or trigger
 *   their checkout.
 *
 * THE METHOD: A TOKEN BUCKET
 *   One shared bucket holds up to RATE_CAPACITY tokens. Every lookup/checkout
 *   attempt TAKES one token. A guess that finds a guest GIVES it back, so honest
 *   guests are never charged; a wrong guess keeps it spent. Tokens come back
 *   by themselves, one every RATE_REFILL_SECONDS, up to the capacity. With no
 *   token left the request is refused with 429 and a Retry-After header.
 *
 *   Sizing (owner, 2026-11-24): at the busiest hour about 30 guests check out
 *   and 1 in 3 makes one mistake = about 10 failures an hour. 10 tokens absorb
 *   a bad moment; +1 token per 2 minutes = 30 an hour = 3x the honest need.
 *   A sweep of all 1 000 keys for one plate then needs about 33 hours.
 *
 * WHY ONE BUCKET FOR THE WHOLE KIOSK (not per plate, not per IP)
 *   One guest uses the kiosk at a time, and every request reaches the server
 *   from the camp's one public IP, which can change. A constant bucket name is
 *   simpler and stricter than an IP, and caps guesses over ALL plates.
 *   A success does NOT refill the bucket: otherwise someone with their own
 *   valid plate + key could reset it between batches of guesses. The success
 *   only returns its own token (net cost zero).
 *
 * WHY THE TOKEN IS TAKEN BEFORE THE LOOKUP
 *   Taking and checking happen in ONE UPDATE statement, so two simultaneous
 *   requests cannot both see "1 token left". The database applies one
 *   UPDATE at a time to a row. Taking first and refunding on success is also
 *   what makes that atomic; "check, look up, then charge" would not be.
 *
 * WHY THE DATABASE CLOCK
 *   UNIX_TIMESTAMP(NOW(3)) is evaluated by the database, so PHP and the database
 *   can never disagree about elapsed time. (NOW(3) = now with milliseconds;
 *   the bare form UNIX_TIMESTAMP(3) would NOT work: the 3 is read as a date.)
 *
 * The table is created by dev/rate-limit.sql.
 */

declare(strict_types=1);

const RATE_BUCKET           = 'kiosk_guess';
const RATE_CAPACITY         = 10;     /* tokens in a full bucket                */
const RATE_REFILL_SECONDS   = 120;    /* seconds for one token to come back     */

/**
 * Tries to take one token.
 *
 * @return array{allowed: bool, retry_after: int}  retry_after in seconds, 0 when allowed
 * @throws PDOException  table missing or database error (callers answer 500)
 */
function rate_limit_take(PDO $pdo): array
{
    /* SET is evaluated left to right in MySQL/MariaDB: `tokens` is computed from
       the OLD updated_at, then updated_at is overwritten. Do not swap the order.
       The same refill expression is in WHERE (old values) so a bucket below 1
       token is left untouched and the UPDATE changes 0 rows. */
    $sql = '
        UPDATE `rate_limit`
           SET `tokens`     = LEAST(:cap1, `tokens` + (UNIX_TIMESTAMP(NOW(3)) - `updated_at`) / :refill1) - 1,
               `updated_at` = UNIX_TIMESTAMP(NOW(3))
         WHERE `bucket` = :bucket
           AND LEAST(:cap2, `tokens` + (UNIX_TIMESTAMP(NOW(3)) - `updated_at`) / :refill2) >= 1
    ';
    $params = [
        ':cap1' => RATE_CAPACITY, ':cap2' => RATE_CAPACITY,
        ':refill1' => RATE_REFILL_SECONDS, ':refill2' => RATE_REFILL_SECONDS,
        ':bucket' => RATE_BUCKET,
    ];

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ($stmt->rowCount() === 1) {
        return ['allowed' => true, 'retry_after' => 0];
    }

    /* Refused, or the bucket row does not exist yet. Find out which. */
    $q = $pdo->prepare('
        SELECT LEAST(:cap, `tokens` + (UNIX_TIMESTAMP(NOW(3)) - `updated_at`) / :refill) AS available
          FROM `rate_limit` WHERE `bucket` = :bucket
    ');
    $q->execute([':cap' => RATE_CAPACITY, ':refill' => RATE_REFILL_SECONDS, ':bucket' => RATE_BUCKET]);
    $row = $q->fetch();

    if ($row === false) {
        /* First use: create the full bucket (INSERT IGNORE = harmless if a
           parallel request created it first), then try once more. */
        $pdo->prepare('INSERT IGNORE INTO `rate_limit` (`bucket`, `tokens`, `updated_at`)
                       VALUES (:bucket, :cap, UNIX_TIMESTAMP(NOW(3)))')
            ->execute([':bucket' => RATE_BUCKET, ':cap' => RATE_CAPACITY]);
        $stmt->execute($params);
        if ($stmt->rowCount() === 1) {
            return ['allowed' => true, 'retry_after' => 0];
        }
        $row = ['available' => 0];
    }

    $missing = 1.0 - (float) $row['available'];          /* tokens still needed       */
    return ['allowed' => false, 'retry_after' => max(1, (int) ceil($missing * RATE_REFILL_SECONDS))];
}

/**
 * Gives back the token of an attempt that found a guest (or hit a server
 * error). The bucket never goes above its capacity. `updated_at` is left
 * alone: the stored token count is simply one higher at the same moment.
 */
function rate_limit_refund(PDO $pdo): void
{
    $pdo->prepare('UPDATE `rate_limit` SET `tokens` = LEAST(:cap, `tokens` + 1) WHERE `bucket` = :bucket')
        ->execute([':cap' => RATE_CAPACITY, ':bucket' => RATE_BUCKET]);
}

/**
 * Ends the request with 429 when no token was available.
 *
 * @param array{allowed: bool, retry_after: int} $result  from rate_limit_take()
 * @param array<string,mixed> $body  JSON body in the endpoint's own shape
 */
function rate_limit_deny(array $result, array $body): never
{
    header('Retry-After: ' . $result['retry_after']);
    json_response(429, $body);
}
