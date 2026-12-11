<?php
/**
 * Checks for app/lib/checkoutToken.php against the DEV database (needs the docker
 * DB running and the checkout_token table: dev/checkout-token.sql).
 *
 * Run (PowerShell, repo folder):
 *   $env:DB_ENV_PATH="C:\kiosk-secrets\db.env"; php dev/test-checkout-token.php
 *   (exit code 0 = all pass)
 *
 * It EMPTIES the checkout_token table before and after. Dev database only.
 * No HTTP is involved: it calls the functions directly. The HTTP side (lookup.php
 * returns the token only when nothing is due) is in dev/test-api.sh.
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/http.php';
require __DIR__ . '/../app/lib/backendGate.php';
require __DIR__ . '/../app/lib/checkoutToken.php';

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

function rows(PDO $pdo, string $where = '1=1'): array
{
    return $pdo->query("SELECT * FROM `checkout_token` WHERE $where ORDER BY `expires_at`")->fetchAll();
}
function now(PDO $pdo): int
{
    return (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
}
/* Inserts a row directly, to set up a case. */
function seed(PDO $pdo, string $label, int $regId, int $expiresInSeconds, ?int $usedAgoSeconds = null): string
{
    $hash = hash('sha256', $label);
    $pdo->prepare('INSERT INTO `checkout_token` (`token_hash`,`registration_id`,`expires_at`,`used_at`)
                   VALUES (:h,:r, UNIX_TIMESTAMP() + :e, ' . ($usedAgoSeconds === null ? 'NULL' : 'UNIX_TIMESTAMP() - ' . $usedAgoSeconds) . ')')
        ->execute([':h' => $hash, ':r' => $regId, ':e' => $expiresInSeconds]);
    return $hash;
}

check('TTL is 180 s',  CHECKOUT_TOKEN_TTL_SECONDS, 180);
check('keep is 3600 s', CHECKOUT_TOKEN_KEEP_SECONDS, 3600);

/* ── A fresh token ── */
$pdo->exec('DELETE FROM `checkout_token`');
$t = checkout_token_issue($pdo, 7);
check('token is 64 lowercase hex characters', (bool) preg_match('/^[0-9a-f]{64}$/', $t), true);
$r = rows($pdo);
check('one row stored',                         count($r), 1);
check('the row holds the HASH',                 $r[0]['token_hash'], hash('sha256', $t));
check('the token itself is NOT stored',         rows($pdo, "token_hash = '$t'"), []);
check('bound to registration 7',                (int) $r[0]['registration_id'], 7);
check('used_at is NULL',                        $r[0]['used_at'], null);
$ttl = (int) $r[0]['expires_at'] - now($pdo);
check('expires in about 180 s',                 $ttl >= 178 && $ttl <= 180, true);

/* ── Two tokens are never equal ── */
$pdo->exec('DELETE FROM `checkout_token`');
$a = checkout_token_issue($pdo, 1);
$b = checkout_token_issue($pdo, 2);
check('tokens differ',                          $a !== $b, true);
check('two guests = two live rows',             count(rows($pdo)), 2);

/* ── Same guest again: the earlier UNUSED token is removed ── */
$pdo->exec('DELETE FROM `checkout_token`');
$first  = checkout_token_issue($pdo, 5);
$second = checkout_token_issue($pdo, 5);
$r = rows($pdo, 'registration_id = 5');
check('guest 5 has exactly one live row',       count($r), 1);
check('and it is the newest token',             $r[0]['token_hash'], hash('sha256', $second));
check('the first token is gone',                rows($pdo, "token_hash = '" . hash('sha256', $first) . "'"), []);

/* ── Other guests are untouched by that ── */
$pdo->exec('DELETE FROM `checkout_token`');
$other = seed($pdo, 'other-guest', 8, 100);
checkout_token_issue($pdo, 5);
checkout_token_issue($pdo, 5);
check('guest 8 token survives guest 5 reissue', count(rows($pdo, "token_hash = '$other'")), 1);

/* ── A USED token of the same guest is kept (it is evidence, not a live permit) ── */
$pdo->exec('DELETE FROM `checkout_token`');
$used = seed($pdo, 'used-one', 5, 100, 10);
checkout_token_issue($pdo, 5);
check('used token of the same guest is kept',   count(rows($pdo, "token_hash = '$used'")), 1);

/* ── Housekeeping by age ── */
$pdo->exec('DELETE FROM `checkout_token`');
$old      = seed($pdo, 'expired-2h-ago',   1, -7200);            /* expired 2 h ago: removed            */
$oldUsed  = seed($pdo, 'used-and-old',     2, -7200, 7300);      /* used and long expired: removed      */
$recent   = seed($pdo, 'expired-10min-ago', 3, -600);            /* expired 10 min ago: kept (trail)    */
$live     = seed($pdo, 'still-valid',       4, 100);             /* valid: kept                         */
checkout_token_issue($pdo, 99);
check('row expired 2 h ago is deleted',         count(rows($pdo, "token_hash = '$old'")), 0);
check('used row expired 2 h ago is deleted',    count(rows($pdo, "token_hash = '$oldUsed'")), 0);
check('row expired 10 min ago is kept',         count(rows($pdo, "token_hash = '$recent'")), 1);
check('valid row is kept',                      count(rows($pdo, "token_hash = '$live'")), 1);

/* ── The hash helper is plain SHA-256 (known test vector for "abc") ── */
check('hash helper = sha256 hex',               checkout_token_hash('abc'),
      'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');

/* ── Claiming a token (checkout.php): checkout_token_claim() ── */
check('well-formed accepts 64 lowercase hex',   checkout_token_well_formed(str_repeat('a', 64)), true);
check('well-formed rejects uppercase',          checkout_token_well_formed(str_repeat('A', 64)), false);
check('well-formed rejects 63 characters',      checkout_token_well_formed(str_repeat('a', 63)), false);

$pdo->exec('DELETE FROM `checkout_token`');
$tok = checkout_token_issue($pdo, 11);

$threw = false;
try { checkout_token_claim($pdo, $tok); } catch (LogicException $e) { $threw = true; }
check('claim outside a transaction throws',     $threw, true);

$pdo->beginTransaction();
$res = checkout_token_claim($pdo, $tok);
check('valid token claims, returns its guest',  $res, ['registration_id' => 11]);
$pdo->rollBack();
check('rollback un-spends the token',           rows($pdo, "token_hash = '" . hash('sha256', $tok) . "'")[0]['used_at'], null);

$pdo->beginTransaction();
checkout_token_claim($pdo, $tok);
$pdo->commit();
check('commit keeps the token spent',           rows($pdo, "token_hash = '" . hash('sha256', $tok) . "'")[0]['used_at'] !== null, true);

$pdo->beginTransaction();
check('second claim of a used token refused',   checkout_token_claim($pdo, $tok), ['error' => 'used']);
$pdo->rollBack();

$pdo->beginTransaction();
check('unknown token refused',                  checkout_token_claim($pdo, str_repeat('0', 64)), ['error' => 'unknown']);
$pdo->rollBack();

$expiredHash = seed($pdo, 'claim-expired', 12, -5);
$pdo->exec("UPDATE `checkout_token` SET `token_hash` = '" . hash('sha256', str_repeat('e', 64)) . "' WHERE `token_hash` = '$expiredHash'");
$pdo->beginTransaction();
check('expired token refused',                  checkout_token_claim($pdo, str_repeat('e', 64)), ['error' => 'expired']);
$pdo->rollBack();

/* ── Missing table: issuing fails loudly (callers answer 500). The housekeeping
      error is logged and ignored (the log line below is expected), the INSERT throws. ── */
$pdo->exec('RENAME TABLE `checkout_token` TO `checkout_token_tmp`');
$threw = false;
try { checkout_token_issue($pdo, 1); } catch (PDOException $e) { $threw = true; }
$pdo->exec('RENAME TABLE `checkout_token_tmp` TO `checkout_token`');
check('missing table throws PDOException',      $threw, true);

$pdo->exec('DELETE FROM `checkout_token`');
echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
