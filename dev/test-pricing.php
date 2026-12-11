<?php
/**
 * Unit checks for app/lib/pricing.php. No DB, no server needed.
 * Run: php dev/test-pricing.php     (exit code 0 = all pass)
 *
 * Expected values are worked out by hand from the tariff, NOT by calling the code.
 * The "management system" case reproduces a real screen: 4 h 17 min, 4 A,
 * 54 € already paid -> stay 15 €, total 15 €, raw balance -39 € (shown as 0).
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/pricing.php';

$failures = 0;
function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) { $failures++; }
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label,
           $ok ? '' : "  (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")");
}

/* ── One component: camper 18 €/day, 3 €/extra hour (no one-day minimum) ── */
$c = fn(int $min) => component_cost_cents($min, 1800, 300);
check('camper 0 min      -> 0',             $c(0),                 0);
check('camper 15 min     -> tolerance, 0',  $c(15),                0);
check('camper 16 min     -> 1 h',           $c(16),                300);
check('camper 3 h        -> 3 h',           $c(180),               900);
check('camper 4h17       -> 5 h = 15 €',    $c(257),               1500);
check('camper 6 h        -> 18 (= 1 day)',  $c(360),               1800);
check('camper 10 h       -> capped at 18',  $c(600),               1800);
check('camper exactly 24h',                 $c(1440),              1800);
check('camper 24h15 (tolerance)',           $c(1440 + 15),         1800);
check('camper 24h16 -> +1 extra hour',      $c(1440 + 16),         2100);
check('camper 25h15 -> +1 extra hour',      $c(1440 + 75),         2100);
check('camper 25h16 -> +2 extra hours',     $c(1440 + 76),         2400);
check('camper 30h -> +6 h capped at 18',    $c(1440 + 360),        3600);
check('camper 47h -> capped, not > 2 days', $c(1440 + 23 * 60),    3600);
check('camper 48h -> 2 days',               $c(2880),              3600);
check('camper 72h + 16 min',                $c(4320 + 16),         5400 + 300);

/* ── Extras ── */
check('car 24h16   5 € + 1 €',   component_cost_cents(1456, 500, 100),   600);
check('7A  24h16   6 € + 2 €',   component_cost_cents(1456, 600, 200),   800);
check('7A  extra hours capped',  component_cost_cents(1440 + 300, 600, 200), 1200);
check('10A extra hours capped',  component_cost_cents(1440 + 480, 1000, 200), 2000);
check('4A is free',              component_cost_cents(4320 + 300, 0, 0),  0);

/* ── Breakdown fields ── */
$b = component_breakdown(257, 1800, 300);
check('breakdown days',          $b['days'],          0);
check('breakdown extra_minutes', $b['extra_minutes'], 257);
check('breakdown extra_hours',   $b['extra_hours'],   5);
check('breakdown base',          $b['base_cents'],    0);
check('breakdown extra',         $b['extra_cents'],   1500);

/* ── Full bill (dates in Europe/Rome) ── */
$tz  = new DateTimeZone('Europe/Rome');
$now = new DateTimeImmutable('2026-09-30 15:42:00', $tz);

/* Kiosk case, OLD price list (TARIFF_LEGACY passed explicitly; the new list is tested below).
   arrival 27/09 14:13 -> 3 days 1h29 = 4 320 + 89 min.
   leftover 89 -> ceil(74/60) = 2 extra hours.
   camper 3*1800 + min(600,1800) = 6000
   car    3*500  + min(200, 500) = 1700
   7A     3*600  + min(400, 600) = 2200      total 9900 */
$reg = ['Arrival DateTime' => '2026-09-27 14:13:00', 'Has Car' => 'Y', 'Corrente' => '7',
        'Amount' => null, 'AmountAdvance' => null];
$b = compute_bill($reg, $now, $tz, TARIFF_LEGACY);
check('bill total (kiosk case)',   $b['total_cents'], 9900);
check('bill nothing paid -> due = total', $b['due_cents'], 9900);
check('bill complete', $b['complete'], true);
check('bill has 3 lines', array_column($b['lines'], 'key'), ['stay', 'car', 'power']);
check('power line amps', $b['lines'][2]['amps'], 7);
check('duration', $b['duration'], ['days' => 3, 'hours' => 1, 'minutes' => 29]);

$reg['AmountAdvance'] = '54.00';
$reg['Amount']        = '20.50';
$b = compute_bill($reg, $now, $tz, TARIFF_LEGACY);
check('paid = advance + amount',     $b['paid_cents'], 7450);
check('due = total - paid',          $b['due_cents'],  2450);

$reg['AmountAdvance'] = '500.00';
$b = compute_bill($reg, $now, $tz, TARIFF_LEGACY);
check('overpaid -> due clamped to 0', $b['due_cents'], 0);

/* Management-system case: 11:25 -> 15:42 = 4 h 17 min, 4 A, no car, 54 € paid. */
$reg3 = ['Arrival DateTime' => '2026-09-30 11:25:00', 'Has Car' => 'N', 'Corrente' => '4',
         'AmountAdvance' => '54.00', 'Amount' => null];
$b = compute_bill($reg3, $now, $tz);
check('mgmt: duration',        $b['duration'], ['days' => 0, 'hours' => 4, 'minutes' => 17]);
check('mgmt: lines stay+power', array_column($b['lines'], 'key'), ['stay', 'power']);
check('mgmt: stay total 15 €', $b['lines'][0]['total_cents'], 1500);
check('mgmt: 4A total 0',      $b['lines'][1]['total_cents'], 0);
check('mgmt: bill total 15 €', $b['total_cents'], 1500);
check('mgmt: paid 54 €',       $b['paid_cents'],  5400);
check('mgmt: -39 € shown as 0', $b['due_cents'],  0);
check('mgmt: complete',        $b['complete'],    true);

$reg2 = ['Arrival DateTime' => '2026-09-30 10:00:00', 'Has Car' => 'N', 'Corrente' => 'No'];
$b = compute_bill($reg2, $now, $tz);
check('5h42, no extras -> 6 h = 18 €', $b['total_cents'], 1800);

$b = compute_bill(['Arrival DateTime' => '2026-09-30 10:00:00', 'Corrente' => '5'], $now, $tz);
check('unknown amperage -> incomplete', $b['complete'], false);

$b = compute_bill(['Arrival DateTime' => null, 'Corrente' => '7'], $now, $tz);
check('missing arrival -> incomplete',  $b['complete'], false);

/* ── Tariff selection (tariffs.php) ──
   Same kiosk case: 4 320 + 89 min = 3 days, 2 extra hours, car, 7 A.
   NEW list: camper 3*2000 + min(600,2000) = 6600
             car    3*500  + min(200,500)   = 1700
             7 A    3*500  + min(400,500)   = 1900      total 10 200
   OLD list total is 9 900 (computed above). */
$kiosk = ['Registration Code' => 'R-0100', 'Arrival DateTime' => '2026-09-27 14:13:00',
          'Has Car' => 'Y', 'Corrente' => '7', 'Amount' => null, 'AmountAdvance' => null];
check('new list by default (code not listed)', compute_bill($kiosk, $now, $tz)['total_cents'], 10200);
check('explicit new list',                     compute_bill($kiosk, $now, $tz, TARIFF_CURRENT)['total_cents'], 10200);
check('selector: unlisted code -> current',    tariff_for_registration($kiosk, ['R-0001']), TARIFF_CURRENT);
check('selector: listed code -> legacy',       tariff_for_registration($kiosk, ['R-0001', 'R-0100']), TARIFF_LEGACY);
check('selector: case and spaces ignored',     tariff_for_registration(['Registration Code' => ' r-0100 '], ['R-0100']), TARIFF_LEGACY);
check('selector: empty list -> current',       tariff_for_registration($kiosk, []), TARIFF_CURRENT);
check('selector: missing code -> current',     tariff_for_registration([], ['R-0100']), TARIFF_CURRENT);
check('selector: empty code never matches',    tariff_for_registration(['Registration Code' => ''], ['']), TARIFF_CURRENT);

/* New list, component by component (cents). */
$cur = TARIFF_CURRENT;
check('new camper 24h          -> 20 €',    component_cost_cents(1440, ...$cur['camper']),       2000);
check('new camper 6 h          -> 18 €',    component_cost_cents(360,  ...$cur['camper']),       1800);
check('new camper 7 h          -> cap 20',  component_cost_cents(420,  ...$cur['camper']),       2000);
check('new camper 24h16        -> 23 €',    component_cost_cents(1456, ...$cur['camper']),       2300);
check('new camper 48h          -> 40 €',    component_cost_cents(2880, ...$cur['camper']),       4000);
check('new car 24h             -> 5 €',     component_cost_cents(1440, ...$cur['car']),          500);
check('new car 6 h             -> cap 5',   component_cost_cents(360,  ...$cur['car']),          500);
check('new 4A 3 days           -> 0',       component_cost_cents(4320, ...$cur['power'][4]),     0);
check('new 7A 24h              -> 5 €',     component_cost_cents(1440, ...$cur['power'][7]),     500);
check('new 7A 24h16            -> 7 €',     component_cost_cents(1456, ...$cur['power'][7]),     700);
check('new 7A 24h + 4 h        -> cap 5',   component_cost_cents(1440 + 240, ...$cur['power'][7]), 1000);
check('new 10A 24h             -> 10 €',    component_cost_cents(1440, ...$cur['power'][10]),    1000);
check('new 10A 24h16           -> 12 €',    component_cost_cents(1456, ...$cur['power'][10]),    1200);

/* Legacy list must stay exactly as it was. */
$old = TARIFF_LEGACY;
check('legacy camper 24h       -> 18 €',    component_cost_cents(1440, ...$old['camper']),       1800);
check('legacy 7A 24h           -> 6 €',     component_cost_cents(1440, ...$old['power'][7]),     600);

/* ── Column types of the REAL management-app database ──
   `Corrente` is an INT there (PDO returns an int) and `Has Car` an ENUM('Y','N'); the dev
   database used text. With strict_types a `?string` parameter threw a TypeError for the int
   (found 2026-11-27 from the host's table structure). Both forms must give the same bill. */
$real = [
    'Registration Code' => 'ZZZ00001', 'Arrival DateTime' => '2026-09-29 15:42:00',
    'Has Car' => 'N', 'Corrente' => 7, 'Amount' => '0.00', 'AmountAdvance' => '0.00',
];
$asText = array_merge($real, ['Corrente' => '7']);
$billInt  = compute_bill($real,   $now, $tz);
$billText = compute_bill($asText, $now, $tz);
check('Corrente INT 7 does not throw and equals the text form', $billInt['total_cents'], $billText['total_cents']);
check('Corrente INT 7 is priced as 7 A (power line present)',
      count(array_filter($billInt['lines'], fn($l) => $l['key'] === 'power')), 1);
check('Corrente INT 0 -> no electricity',
      count(array_filter(compute_bill(array_merge($real, ['Corrente' => 0]), $now, $tz)['lines'], fn($l) => $l['key'] === 'power')), 0);
check('Corrente NULL -> no electricity',
      count(array_filter(compute_bill(array_merge($real, ['Corrente' => null]), $now, $tz)['lines'], fn($l) => $l['key'] === 'power')), 0);
check('Corrente INT 5 (not a tariff) is flagged, not priced',
      compute_bill(array_merge($real, ['Corrente' => 5]), $now, $tz)['complete'], false);
check('is_yes accepts int 1',  is_yes(1), true);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
