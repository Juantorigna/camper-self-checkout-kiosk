<?php
/**
 * Checks for app/lib/audit.php against the DEV database (needs the docker DB and
 * the audit_log table: dev/audit-log.sql).
 *
 * Run (PowerShell, repo folder):
 *   $env:DB_ENV_PATH="C:\kiosk-secrets\db.env"; php dev/test-audit.php   (exit code 0 = all pass)
 *
 * It EMPTIES audit_log before and after. Dev database only. No HTTP involved.
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/http.php';
require __DIR__ . '/../app/lib/backendGate.php';
require_once __DIR__ . '/../app/lib/audit.php';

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
function all(PDO $pdo, string $where = '1=1'): array
{
    return $pdo->query("SELECT * FROM `audit_log` WHERE $where ORDER BY `id`")->fetchAll();
}
function reset_log(PDO $pdo): void { $pdo->exec('DELETE FROM `audit_log`'); }

$env = ['AUDIT_PEPPER' => 'test-pepper'];

check('retention is 90 days', AUDIT_RETENTION_DAYS, 90);
check('merge window is 60 s', AUDIT_MERGE_WINDOW_SEC, 60);

/* ── plate hash ── */
$h = audit_plate_hash($env, 'AB123CD');
check('plate hash is 64 hex',                    (bool) preg_match('/^[0-9a-f]{64}$/', (string) $h), true);
check('plate hash is NOT a plain sha256',        $h !== hash('sha256', 'AB123CD'), true);
check('same plate, same hash',                   audit_plate_hash($env, 'AB123CD'), $h);
check('other plate, other hash',                 audit_plate_hash($env, 'AB123CE') !== $h, true);
check('other secret, other hash',                audit_plate_hash(['AUDIT_PEPPER' => 'x'], 'AB123CD') !== $h, true);
check('KIOSK_SECRET_HASH is the fallback secret', audit_plate_hash(['KIOSK_SECRET_HASH' => 'k'], 'AB123CD') === hash_hmac('sha256', 'AB123CD', 'k'), true);
check('no secret = null, never an unkeyed hash', audit_plate_hash([], 'AB123CD'), null);
check('empty plate = null',                      audit_plate_hash($env, ''), null);

/* ── an ordinary row ── */
reset_log($pdo);
check('write returns true', audit_write($pdo, $env, 'lookup_ok', 'ok',
      ['ip' => '203.0.113.5', 'registration_id' => 7, 'plate' => 'AB123CD', 'detail' => 'token_issued']), true);
$r = all($pdo);
check('one row',                                 count($r), 1);
check('event / result stored',                   [$r[0]['event'], $r[0]['result']], ['lookup_ok', 'ok']);
check('ip stored',                               $r[0]['ip'], '203.0.113.5');
check('registration id stored',                  (int) $r[0]['registration_id'], 7);
check('plate stored only as the hash',           $r[0]['plate_hash'], $h);
check('the plate text is nowhere in the row',    strpos(json_encode($r[0]), 'AB123CD'), false);
check('detail stored',                           $r[0]['detail'], 'token_issued');
check('n starts at 1',                           (int) $r[0]['n'], 1);
$age = (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn() - (int) $r[0]['ts'];
check('ts is the DB clock, just now',            $age >= 0 && $age <= 3, true);

/* ── optional context is really optional ── */
reset_log($pdo);
audit_write($pdo, $env, 'checkout_ok', 'ok', ['ip' => '203.0.113.5']);
$r = all($pdo);
check('no registration / plate / detail = NULLs', [$r[0]['registration_id'], $r[0]['plate_hash'], $r[0]['detail']], [null, null, null]);

/* ── detail is cut to 120 characters ── */
reset_log($pdo);
audit_write($pdo, $env, 'checkout_refused', 'refused', ['ip' => '203.0.113.5', 'detail' => str_repeat('x', 300)]);
check('detail cut to 120',                       strlen((string) all($pdo)[0]['detail']), 120);

/* ── never merged events: every one is a row ── */
reset_log($pdo);
for ($i = 0; $i < 3; $i++) { audit_write($pdo, $env, 'checkout_ok', 'ok', ['ip' => '203.0.113.5']); }
check('checkout_ok is never merged (3 rows)',    count(all($pdo, "event = 'checkout_ok'")), 3);
audit_write($pdo, $env, 'barrier_open_commit_failed', 'error', ['ip' => '203.0.113.5']);
audit_write($pdo, $env, 'barrier_open_commit_failed', 'error', ['ip' => '203.0.113.5']);
check('barrier_open_commit_failed is never merged', count(all($pdo, "event = 'barrier_open_commit_failed'")), 2);

/* ── throttled events: merged per event + IP + minute ── */
foreach (AUDIT_THROTTLED_EVENTS as $ev) {
    reset_log($pdo);
    for ($i = 0; $i < 5; $i++) { audit_write($pdo, $env, $ev, 'refused', ['ip' => '198.51.100.1']); }
    $r = all($pdo);
    check("$ev: 5 attempts = 1 row with n = 5",  [count($r), (int) $r[0]['n']], [1, 5]);
}
reset_log($pdo);
audit_write($pdo, $env, 'auth_failed', 'refused', ['ip' => '198.51.100.1']);
audit_write($pdo, $env, 'auth_failed', 'refused', ['ip' => '198.51.100.2']);
check('another IP gets its own row',             count(all($pdo)), 2);
audit_write($pdo, $env, 'rate_limited', 'refused', ['ip' => '198.51.100.1']);
check('another event gets its own row',          count(all($pdo)), 3);

/* ── a merged row is not extended forever: outside the window a new row starts ── */
reset_log($pdo);
audit_write($pdo, $env, 'auth_failed', 'refused', ['ip' => '198.51.100.1']);
$pdo->exec('UPDATE `audit_log` SET `ts` = UNIX_TIMESTAMP() - 120');
audit_write($pdo, $env, 'auth_failed', 'refused', ['ip' => '198.51.100.1']);
check('after the window: a second row',          count(all($pdo)), 2);

/* ── retention: cleanup happens on checkout_ok ── */
reset_log($pdo);
audit_write($pdo, $env, 'lookup_ok', 'ok', ['ip' => '203.0.113.5', 'detail' => 'old']);
audit_write($pdo, $env, 'lookup_ok', 'ok', ['ip' => '203.0.113.5', 'detail' => 'recent']);
$pdo->exec("UPDATE `audit_log` SET `ts` = UNIX_TIMESTAMP() - 91*86400 WHERE `detail` = 'old'");
$pdo->exec("UPDATE `audit_log` SET `ts` = UNIX_TIMESTAMP() - 89*86400 WHERE `detail` = 'recent'");
check('before cleanup both rows exist',          count(all($pdo)), 2);
audit_write($pdo, $env, 'lookup_ok', 'ok', ['ip' => '203.0.113.5', 'detail' => 'no cleanup on other events']);
check('a lookup_ok does NOT clean up',           count(all($pdo, "detail = 'old'")), 1);
audit_write($pdo, $env, 'checkout_ok', 'ok', ['ip' => '203.0.113.5']);
check('checkout_ok removes the 91-day-old row',  count(all($pdo, "detail = 'old'")), 0);
check('checkout_ok keeps the 89-day-old row',    count(all($pdo, "detail = 'recent'")), 1);

/* ── inside a transaction: rolled back with it ── */
reset_log($pdo);
$pdo->beginTransaction();
audit_write($pdo, $env, 'checkout_ok', 'ok', ['ip' => '203.0.113.5']);
$pdo->rollBack();
check('a row written in a rolled-back transaction disappears', count(all($pdo)), 0);
$pdo->beginTransaction();
audit_write($pdo, $env, 'checkout_ok', 'ok', ['ip' => '203.0.113.5']);
$pdo->commit();
check('a row written in a committed transaction stays',        count(all($pdo)), 1);

/* ── a missing table never throws ── */
reset_log($pdo);
$pdo->exec('RENAME TABLE `audit_log` TO `audit_log_tmp`');
$threw = false; $ret = null;
try { $ret = audit_write($pdo, $env, 'lookup_ok', 'ok', ['ip' => '203.0.113.5']); } catch (Throwable $e) { $threw = true; }
$pdo->exec('RENAME TABLE `audit_log_tmp` TO `audit_log`');
check('missing table: no exception',             $threw, false);
check('missing table: returns false',            $ret, false);

reset_log($pdo);
echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
