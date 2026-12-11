<?php
/**
 * kioskView.php — The ONLY fields lookup.php may send to the kiosk browser.
 *
 * WHY (data minimisation, GDPR Art. 5(1)(c), safetyInstructions item 7)
 *   The browser should receive what the screen displays and nothing more. A
 *   copy-everything response would leak any column added to the database later;
 *   an explicit allow-list cannot. Each list below is "what match.js reads", so
 *   adding a field to the screen means adding it here ON PURPOSE.
 *
 *   dev/test-kioskview.php enforces this: it compares these lists with the
 *   fields match.js really reads, so a drift in either direction fails a test.
 *
 * WHAT STAYS ON THE SERVER
 *   id_registrato, Registration Code, Amount, AmountAdvance: the server needs
 *   them (checkout token, price list, paid total) but the browser does not.
 *   The paid TOTAL (paid_cents) is shown, so it is sent; the two columns are not.
 */

declare(strict_types=1);

/** Registration fields match.js displays. Order = order in the JSON. */
const KIOSK_REGISTRATION_FIELDS = [
    'Name', 'Plate', 'Chiavetta', 'Piazzola', 'Category',
    'Corrente', 'Has Car', 'Arrival DateTime', 'Departure DateTime',
];

/** Keys of the bill object match.js reads. */
const KIOSK_BILL_FIELDS = ['complete', 'duration', 'lines', 'total_cents', 'paid_cents', 'due_cents'];

/** Keys of each bill line match.js reads. (extra_hours is the BILLED hours: internal.) */
const KIOSK_BILL_LINE_FIELDS = ['key', 'amps', 'days', 'extra_minutes', 'base_cents', 'extra_cents', 'total_cents'];

/**
 * @param array<string,mixed> $registration  row from find_active_registration()
 * @param ?string $arrivalIso    arrival as ISO 8601 with offset (null if unknown)
 * @param string  $departureIso  "now" as ISO 8601 with offset
 * @return array<string,mixed>   exactly KIOSK_REGISTRATION_FIELDS, nothing else
 */
function kiosk_registration_view(array $registration, ?string $arrivalIso, string $departureIso): array
{
    $source = $registration;
    $source['Arrival DateTime']   = $arrivalIso;      /* ISO, not the naive DB string */
    $source['Departure DateTime'] = $departureIso;    /* the moment of lookup, not the DB value */

    $view = [];
    foreach (KIOSK_REGISTRATION_FIELDS as $field) {
        $view[$field] = $source[$field] ?? null;
    }
    return $view;
}

/**
 * @param array<string,mixed> $bill  result of compute_bill()
 * @return array<string,mixed>       only KIOSK_BILL_FIELDS, lines cut to KIOSK_BILL_LINE_FIELDS
 */
function kiosk_bill_view(array $bill): array
{
    $view = [];
    foreach (KIOSK_BILL_FIELDS as $field) {
        $view[$field] = $bill[$field] ?? null;
    }

    $lines = [];
    foreach ($bill['lines'] ?? [] as $line) {
        $clean = [];
        foreach (KIOSK_BILL_LINE_FIELDS as $field) {
            $clean[$field] = $line[$field] ?? null;
        }
        $lines[] = $clean;
    }
    $view['lines'] = $lines;
    return $view;
}
