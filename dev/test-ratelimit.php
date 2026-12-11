<?php
/**
 * Checks for app/lib/ratelimit.php against the DEV database (needs the docker DB
 * running and the rate_limit table: dev/rate-limit.sql).
 *
 * Run (PowerShell, repo folder):
 *   $env:DB_ENV_PATH="C:\kiosk-secrets\db.env"
 *   php dev/test-ratelimit.php          (exit code 0 = all pass)
 *
 * It rewrites the single `rate_limit` row to set up each case and leaves the
 * bucket full at the end. Do NOT run it against a production database.
 * No HTTP is involved: it calls the functions directly.
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/http.php';
require __DIR__ . '/../app/lib/backendGate.php';
require __DIR__ . '/../app/lib/ratelimit.php';

$pdo = connect_db(load_env());

$failures = 0;
function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) { $failures++; }
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label,
           $ok ? '' : "  (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")");
}

/* Puts the bucket in a known state: $tokens tokens, last updated $secondsAgo s ago. */
function set_bucket(PDO $pdo, float $tokens, int $secondsAgo = 0): void
{
    $pdo->prepare('UPDATE `rate_limit` SET `tokens` = :t, `updated_at` = UNIX_TIMESTAMP(NOW(3)) - :s WHERE `bucket` = :b')
        ->execute([':t' => $tokens, ':s' => $secondsAgo, ':b' => RATE_BUCKET]);
}

/* Tokens available right now, rounded, computed by the database. */
function available(PDO $pdo): float
{
    $q = $pdo->prepare('SELECT ROUND(LEAST(:c, `tokens` + (UNIX_TIMESTAMP(NOW(3)) - `updated_at`) / :r), 1) AS a
                          FROM `rate_limit` WHERE `bucket` = :b');
    $q->execute([':c' => RATE_CAPACITY, ':r' => RATE_REFILL_SECONDS, ':b' => RATE_BUCKET]);
    return (float) $q->fetch()['a'];
}

/* Setting that the owner chose: 10 tokens, +1 per 120 s. */
check('capacity is 10',        RATE_CAPACITY, 10);
check('refill is 120 s/token', RATE_REFILL_SECONDS, 120);

/* ── Exhausting a full bucket ── */
set_bucket($pdo, 10);
$allowed = 0;
for ($i = 0; $i < 10; $i++) { $allowed += rate_limit_take($pdo)['allowed'] ? 1 : 0; }
check('10 takes from a full bucket are allowed', $allowed, 10);
$r = rate_limit_take($pdo);
check('11th take is refused',                   $r['allowed'], false);
check('Retry-After is about one refill period', $r['retry_after'] >= 119 && $r['retry_after'] <= 120, true);

/* ── Refund: a hit gives its token back ── */
set_bucket($pdo, 5);
rate_limit_take($pdo);                      /* 4 left */
rate_limit_refund($pdo);                    /* back to 5 */
check('take then refund = no net cost',     available($pdo), 5.0);

/* ── Refund never exceeds the capacity ── */
set_bucket($pdo, 10);
rate_limit_refund($pdo);
check('refund on a full bucket stays at 10', available($pdo), 10.0);

/* ── Success cannot reset a half-empty bucket ── */
set_bucket($pdo, 3);
rate_limit_take($pdo);                      /* wrong guess: 2 left, token kept */
rate_limit_take($pdo); rate_limit_refund($pdo);   /* right guess: net zero */
rate_limit_take($pdo);                      /* wrong guess: 1 left */
rate_limit_take($pdo); rate_limit_refund($pdo);   /* right guess: net zero */
check('wrong,right,wrong,right from 3 leaves 1', available($pdo), 1.0);

/* ── Refill over time (simulated by moving the timestamp back) ── */
set_bucket($pdo, 0, 240);                   /* 240 s = 2 tokens */
check('0 tokens + 240 s = 2 tokens',        available($pdo), 2.0);
check('first take after waiting is allowed',  rate_limit_take($pdo)['allowed'], true);
check('second take is allowed',               rate_limit_take($pdo)['allowed'], true);
check('third take is refused',                rate_limit_take($pdo)['allowed'], false);

set_bucket($pdo, 0, 100000);                /* a long idle time must cap at 10 */
check('long idle time caps at the capacity', available($pdo), 10.0);

/* ── Missing row is recreated, full ── */
$pdo->exec("DELETE FROM `rate_limit` WHERE `bucket` = '" . RATE_BUCKET . "'");
check('missing row: first take is allowed', rate_limit_take($pdo)['allowed'], true);
check('missing row: bucket recreated with 9 left', available($pdo), 9.0);

set_bucket($pdo, (float) RATE_CAPACITY);    /* leave the dev bucket full */

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
