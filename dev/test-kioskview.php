<?php
/**
 * Checks for app/lib/kioskView.php (data minimisation, safetyInstructions item 7).
 * No database, no HTTP.
 *
 * Run (PowerShell, repo folder):   php dev/test-kioskview.php   (exit code 0 = all pass)
 *
 * Two kinds of checks:
 *   1. The views contain EXACTLY the allow-listed keys, whatever the input row holds.
 *   2. The allow-lists equal the fields main/js/match.js really reads, so a field
 *      added to the screen but not to the list (or the reverse) fails here.
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/pricing.php';
require __DIR__ . '/../app/lib/kioskView.php';

$failures = 0;
function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) { $failures++; }
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label,
           $ok ? '' : "  (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")");
}
function sorted(array $a): array { sort($a); return array_values(array_unique($a)); }

/* A row with EVERYTHING the database could hold, including internal and unused columns. */
$row = [
    'id_registrato' => 42, 'Registration Code' => 'R-9999', 'Name' => 'Mario Rossi',
    'Nationality' => 'IT', 'Quanti' => 2, 'Category' => 'Camper', 'Caravan Confirmation' => 'Y',
    'Lunghezza' => 6.5, 'Plate' => 'AB123CD', 'Piazzola' => 12, 'Chiavetta' => '17', 'Corrente' => '7',
    'Has Car' => 'Y', 'Arrival DateTime' => '2026-11-20 10:00:00', 'Departure DateTime' => '2026-01-01 00:00:00',
    'Amount' => '9999.00', 'AmountAdvance' => '0.00', 'Telefono' => '+39 000', 'Mail' => 'x@example.com',
];

/* ── 1a. Registration view ── */
$v = kiosk_registration_view($row, '2026-11-20T10:00:00+01:00', '2026-11-25T12:00:00+01:00');
check('registration view has exactly the allow-listed keys', array_keys($v), KIOSK_REGISTRATION_FIELDS);
foreach (['id_registrato', 'Registration Code', 'Amount', 'AmountAdvance', 'Nationality', 'Quanti',
          'Caravan Confirmation', 'Lunghezza', 'Telefono', 'Mail'] as $secret) {
    check("registration view does not contain $secret", array_key_exists($secret, $v), false);
}
check('arrival comes from the ISO argument, not the DB string', $v['Arrival DateTime'], '2026-11-20T10:00:00+01:00');
check('departure is "now", not the stored value',               $v['Departure DateTime'], '2026-11-25T12:00:00+01:00');
check('a missing column becomes null, not an error',
      kiosk_registration_view(['Name' => 'X'], null, 'd')['Plate'], null);

/* ── 1b. Bill view ── */
$tz   = new DateTimeZone('Europe/Rome');
$bill = compute_bill($row, new DateTimeImmutable('2026-11-25 12:00:00', $tz), $tz);
check('compute_bill still has extra_hours (internal)', array_key_exists('extra_hours', $bill['lines'][0]), true);
$bv = kiosk_bill_view($bill);
check('bill view has exactly the allow-listed keys',   array_keys($bv), KIOSK_BILL_FIELDS);
check('lines survive',                                 count($bv['lines']) === count($bill['lines']) && count($bv['lines']) > 0, true);
foreach ($bv['lines'] as $i => $line) {
    check("bill line $i has exactly the allow-listed keys", array_keys($line), KIOSK_BILL_LINE_FIELDS);
}
check('extra_hours is not sent',                       array_key_exists('extra_hours', $bv['lines'][0]), false);
check('numbers are unchanged by the view',             [$bv['total_cents'], $bv['paid_cents'], $bv['due_cents'], $bv['complete']],
                                                       [$bill['total_cents'], $bill['paid_cents'], $bill['due_cents'], $bill['complete']]);
check('duration is unchanged',                         $bv['duration'], $bill['duration']);

/* ── 2. The lists equal what match.js reads ── */
$js = (string) file_get_contents(__DIR__ . '/../main/js/match.js');

preg_match_all("/\\breg\\.([A-Za-z_]+)|\\breg\\['([^']+)'\\]/", $js, $m);
$regRead = sorted(array_merge(array_filter($m[1]), array_filter($m[2])));
check('KIOSK_REGISTRATION_FIELDS == fields match.js reads from reg', sorted(KIOSK_REGISTRATION_FIELDS), $regRead);

preg_match_all('/\\bbill\\.([A-Za-z_]+)/', $js, $m);
check('KIOSK_BILL_FIELDS == fields match.js reads from bill', sorted(KIOSK_BILL_FIELDS), sorted($m[1]));

preg_match_all('/\\bline\\.([A-Za-z_]+)/', $js, $m);
check('KIOSK_BILL_LINE_FIELDS == fields match.js reads from a bill line', sorted(KIOSK_BILL_LINE_FIELDS), sorted($m[1]));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
