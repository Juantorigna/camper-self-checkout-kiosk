<?php
/**
 * pricing.php — Stay price calculation (pure functions, no DB, no output).
 *
 * WHY THIS LIVES ON THE SERVER
 *   The tablet is untrusted (see safetyInstructions.md). If the browser computed
 *   the price, anyone could forge it. The browser only DISPLAYS what this file
 *   computes. The future checkout.php must call the same function, so the amount
 *   shown to the guest and the amount stored in `Total Charge` can never differ.
 *
 * WHY CENTS
 *   Money is handled as integer cents. Floats cannot represent 0.10 exactly
 *   (0.1 + 0.2 !== 0.3), so 3 * 0.10 style sums drift. Integers do not.
 *
 * TARIFF (prices live in tariffs.php; this file only applies them)
 *   Each component (camper, extra car/trailer, electricity) has:
 *     · a price per full 24 h block ("day")
 *     · a price per extra hour beyond the last full 24 h block
 *   Extra hours are capped at the price of one more 24 h block ("up to the
 *   relative step"): once extra hours would cost more than a whole day, the
 *   guest is simply charged the next day.
 *   Tolerance: the first 15 minutes over a 24 h block, or over any extra
 *   hour, are free.
 *   There is NO one-day minimum: a 4 h 17 min stay is 0 days + 5 extra hours,
 *   exactly as in the management system.
 */

declare(strict_types=1);

require_once __DIR__ . '/tariffs.php';

const TARIFF_TOLERANCE_MIN = 15;

/**
 * Breakdown of ONE component for a stay of $minutes minutes.
 *
 * @param int $minutes     Whole minutes between arrival and departure (>= 0)
 * @param int $dayCents    Price of one 24 h block
 * @param int $hourCents   Price of one extra hour
 *
 * @return array{
 *   days: int, extra_minutes: int, extra_hours: int,
 *   base_cents: int, extra_cents: int, total_cents: int
 * }
 *   extra_minutes = real time left over after the full days (what the guest
 *                   sees, e.g. "4 hours, 17 minutes");
 *   extra_hours   = hours actually BILLED after tolerance and rounding up.
 */
function component_breakdown(int $minutes, int $dayCents, int $hourCents): array
{
    $minutes = max(0, $minutes);

    /* Full 24 h blocks (can be 0 for a short stay). */
    $days = intdiv($minutes, 1440);

    /* Minutes left over after those blocks. */
    $leftover = $minutes - $days * 1440;

    /* Tolerance: only what exceeds 15 min counts, then round UP to whole hours.
       Examples: 10 min -> 0 h | 16 min -> 1 h | 75 min -> 1 h | 76 min -> 2 h. */
    $extraHours = $leftover > TARIFF_TOLERANCE_MIN
        ? intdiv($leftover - TARIFF_TOLERANCE_MIN + 59, 60)
        : 0;

    /* Extra hours never cost more than one more day. */
    $extra = min($extraHours * $hourCents, $dayCents);
    $base  = $days * $dayCents;

    return [
        'days'          => $days,
        'extra_minutes' => $leftover,
        'extra_hours'   => $extraHours,
        'base_cents'    => $base,
        'extra_cents'   => $extra,
        'total_cents'   => $base + $extra,
    ];
}

/**
 * Cost in cents of ONE component (shortcut for the total of the breakdown).
 */
function component_cost_cents(int $minutes, int $dayCents, int $hourCents): int
{
    return component_breakdown($minutes, $dayCents, $hourCents)['total_cents'];
}

/**
 * Maps the `Has Car` column to a boolean (same words as match.js).
 * Accepts int too: the column type differs between databases (the real one is
 * an ENUM, a MySQL TINYINT would come back as an int).
 */
function is_yes(int|string|null $value): bool
{
    return in_array(strtolower(trim((string) $value)), ['y', 'yes', 'si', 'sì', '1'], true);
}

/**
 * Maps the `Corrente` column to a tariff. The column is an INT in the real
 * management-app database (PDO then returns an int) and text in the dev database;
 * with declare(strict_types=1) a `?string` parameter threw a TypeError for the
 * int, so every guest with electricity got a 500 (found 2026-11-27 by reading
 * the host's table structure). Both types are accepted and cast to string.
 *
 * @param array $powerTable  the 'power' part of a price list (amperage => [day, hour])
 *
 * @return array{0: bool, 1: ?int, 2: ?array} [recognised, amperage|null, tariff|null]
 *         "" / "0" / "no" -> [true, null, null]      (no electricity)
 *         "4" / "7" / "10" -> [true, 4|7|10, [day, hour]]
 *         anything else    -> [false, null, null]    (cannot be priced, see below)
 */
function power_tariff(int|string|null $corrente, array $powerTable): array
{
    $v = strtolower(trim((string) $corrente));
    if ($v === '' || $v === '0' || $v === 'no' || $v === 'n') {
        return [true, null, null];
    }
    if (ctype_digit($v) && isset($powerTable[(int) $v])) {
        return [true, (int) $v, $powerTable[(int) $v]];
    }
    return [false, null, null];
}

/**
 * Full bill for one registration.
 *
 * @param array              $reg       Row from `registrati` (column names as in the DB)
 * @param DateTimeImmutable  $departure "Now", supplied by the caller (testable)
 * @param DateTimeZone       $tz        Timezone the DB datetimes are expressed in
 * @param ?array             $tariff    Price list; null = pick it from the row
 *                                      (tariff_for_registration(), see tariffs.php)
 *
 * @return array{
 *   duration: array{days: int, hours: int, minutes: int},
 *   lines: list<array>,
 *   total_cents: int, paid_cents: int, due_cents: int, complete: bool
 * }
 *   lines: one entry per priced component, in display order. Each is the
 *          component_breakdown() array plus 'key' ('stay' | 'car' | 'power')
 *          and 'amps' (int for 'power', else null). Car and power appear only
 *          when the guest has them.
 *   due_cents is clamped at 0: an over-payment is never shown as negative.
 *   complete=false means the price could not be worked out (missing arrival
 *   time or an unknown amperage); the UI must then send the guest to reception
 *   instead of showing a number that might be too low.
 */
function compute_bill(array $reg, DateTimeImmutable $departure, DateTimeZone $tz, ?array $tariff = null): array
{
    /* The interception point: lookup.php and checkout.php both call this
       function with the registration row, so both get the same price list. */
    $tariff ??= tariff_for_registration($reg);

    $complete = true;

    $arrivalRaw = $reg['Arrival DateTime'] ?? null;
    if ($arrivalRaw === null || $arrivalRaw === '') {
        $complete = false;
        $minutes  = 0;
    } else {
        $arrival = new DateTimeImmutable((string) $arrivalRaw, $tz);
        $minutes = max(0, intdiv($departure->getTimestamp() - $arrival->getTimestamp(), 60));
    }

    $lines = [];

    $lines[] = ['key' => 'stay', 'amps' => null]
             + component_breakdown($minutes, $tariff['camper'][0], $tariff['camper'][1]);

    if (is_yes($reg['Has Car'] ?? null)) {
        $lines[] = ['key' => 'car', 'amps' => null]
                 + component_breakdown($minutes, $tariff['car'][0], $tariff['car'][1]);
    }

    [$recognised, $amps, $power] = power_tariff($reg['Corrente'] ?? null, $tariff['power']);
    if (!$recognised) {
        $complete = false;
    } elseif ($power !== null) {
        $lines[] = ['key' => 'power', 'amps' => $amps]
                 + component_breakdown($minutes, $power[0], $power[1]);
    }

    $total = 0;
    foreach ($lines as $line) {
        $total += $line['total_cents'];
    }

    /* Already paid = advance payment + payment recorded on the registration.
       NULL counts as 0. ASSUMPTION: the two columns are separate amounts. */
    $paid = (int) round(((float) ($reg['AmountAdvance'] ?? 0) + (float) ($reg['Amount'] ?? 0)) * 100);

    return [
        'duration'    => [
            'days'    => intdiv($minutes, 1440),
            'hours'   => intdiv($minutes % 1440, 60),
            'minutes' => $minutes % 60,
        ],
        'lines'       => $lines,
        'total_cents' => $total,
        'paid_cents'  => $paid,
        'due_cents'   => max(0, $total - $paid),
        'complete'    => $complete,
    ];
}
