<?php
/**
 * Unit checks for app/lib/auth.php (pure functions, no server, no DB).
 * Run: php dev/test-auth.php     (exit code 0 = all pass)
 *
 * Expected values are NOT computed by the code under test: SHA-256("abc") is the
 * published test vector from FIPS 180-4 (also in RFC 6234).
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/auth.php';

$failures = 0;
function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) { $failures++; }
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label,
           $ok ? '' : "  (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")");
}

$abcHash = 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad';

/* ── Secret comparison ── */
check('right secret matches',            kiosk_secret_matches('abc', $abcHash), true);
check('hash in capitals still matches',  kiosk_secret_matches('abc', strtoupper($abcHash)), true);
check('wrong secret',                    kiosk_secret_matches('abd', $abcHash), false);
check('secret with trailing space',      kiosk_secret_matches('abc ', $abcHash), false);
check('empty secret never matches',      kiosk_secret_matches('', $abcHash), false);
check('empty stored hash never matches', kiosk_secret_matches('abc', ''), false);
check('sending the HASH is not enough',  kiosk_secret_matches($abcHash, $abcHash), false);

/* ── When may KIOSK_AUTH_MODE=off be honoured? ── */
foreach (['127.0.0.1', '::1', '10.1.2.3', '172.16.0.5', '172.31.255.1', '192.168.1.10'] as $ip) {
    check("off allowed for local/private $ip", kiosk_auth_off_allowed($ip), true);
}
foreach (['8.8.8.8', '93.184.216.34', '172.32.0.1', '192.169.1.1', '2606:4700:4700::1111'] as $ip) {
    check("off IGNORED for public $ip", kiosk_auth_off_allowed($ip), false);
}
foreach (['', 'not-an-ip', '999.1.1.1'] as $ip) {
    check("off IGNORED for invalid '" . $ip . "'", kiosk_auth_off_allowed($ip), false);
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
