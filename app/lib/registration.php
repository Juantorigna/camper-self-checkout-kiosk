<?php
/**
 * registration.php — Finding the guest's active registration.
 *
 * lookup.php (show the bill) and checkout.php (move the row, open the barrier)
 * MUST find exactly the same row for the same plate + key. Both therefore call
 * find_active_registration() below instead of each writing its own query.
 */

declare(strict_types=1);

/** Columns every finder returns. One list, so lookup and checkout see the same fields.
 *  Only what the server needs (id, code, pricing inputs, paid amounts) or the screen
 *  displays (see kioskView.php); nothing else is read from the database (item 7). */
const REGISTRATION_COLUMNS = '
            `id_registrato`,
            `Registration Code`,
            `Name`,
            `Category`,
            `Plate`,
            `Piazzola`,
            `Chiavetta`,
            `Corrente`,
            `Has Car`,
            `Arrival DateTime`,
            `Amount`,
            `AmountAdvance`
';

/**
 * Plate as typed by the guest → canonical form: uppercase, A-Z 0-9 only.
 * Returns '' when the result is empty or longer than 20 characters.
 */
function sanitize_plate(string $raw): string
{
    $plate = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($raw))) ?? '';
    return ($plate === '' || mb_strlen($plate, 'UTF-8') > 20) ? '' : $plate;
}

/**
 * Key number as typed → digits only. Returns '' when empty or longer than 3.
 */
function sanitize_key(string $raw): string
{
    $key = preg_replace('/[^0-9]/', '', trim($raw)) ?? '';
    return ($key === '' || mb_strlen($key, 'UTF-8') > 3) ? '' : $key;
}

/**
 * Fetches the one ACTIVE registration for a plate + key, or null.
 *
 * Plate comparison: the stored plate is upper-cased and stripped of spaces,
 * dashes and dots before comparing, because the management system may store
 * "M AB 1234" while the guest types "MAB1234" (sanitize_plate removes
 * everything but letters and digits from the guest's input).
 *
 * @param bool $forUpdate  true → adds FOR UPDATE: the row is LOCKED until the
 *                         surrounding transaction ends, so a second request for
 *                         the same guest waits instead of racing. Only valid
 *                         inside PDO::beginTransaction().
 * @return array<string,mixed>|null
 */
function find_active_registration(PDO $pdo, string $plate, string $key, bool $forUpdate = false): ?array
{
    $sql = '
        SELECT
'
        . REGISTRATION_COLUMNS . '
        FROM `registrati`
        WHERE REPLACE(REPLACE(REPLACE(UPPER(`Plate`), \' \', \'\'), \'-\', \'\'), \'.\', \'\') = :plate
          AND `Chiavetta` = :key
          AND `Active`    = :active
        LIMIT 1
    ' . ($forUpdate ? ' FOR UPDATE' : '');

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':plate'  => $plate,
        ':key'    => $key,
        ':active' => 'Y',
    ]);

    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * Fetches the ACTIVE registration with this id, or null.
 *
 * Used by checkout.php: the checkout token (checkoutToken.php) is bound to an
 * id, so checkout never needs the plate and key again. The same 'Active' rule
 * as above applies: a guest who has already left cannot be checked out twice.
 *
 * @param bool $forUpdate  true → FOR UPDATE row lock (inside a transaction only)
 * @return array<string,mixed>|null
 */
function find_active_registration_by_id(PDO $pdo, int $id, bool $forUpdate = false): ?array
{
    $sql = '
        SELECT
' . REGISTRATION_COLUMNS . '
        FROM `registrati`
        WHERE `id_registrato` = :id
          AND `Active`        = :active
        LIMIT 1
    ' . ($forUpdate ? ' FOR UPDATE' : '');

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $id, ':active' => 'Y']);

    $row = $stmt->fetch();
    return $row === false ? null : $row;
}
