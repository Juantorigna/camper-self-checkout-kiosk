<?php
/**
 * tariffs.php — The price lists, and which one applies to a registration.
 *
 * WHY A SEPARATE FILE
 *   pricing.php knows HOW to turn minutes into money. This file knows WHICH
 *   prices to use. When prices change again, only this file changes.
 *
 * TWO PRICE LISTS
 *   TARIFF_CURRENT  valid from 20 Nov 2026, used by default.
 *   TARIFF_LEGACY   valid until 19 Nov 2026, used only for the registrations
 *                   listed in app/config/legacy-registrations.php.
 *
 * Each entry is [price per 24 h, price per extra hour], in integer cents.
 * Extra hours never cost more than one more 24 h block (see pricing.php).
 * Keys of 'power' are the amperage stored in `Corrente`.
 */

declare(strict_types=1);

const TARIFF_LEGACY = [
    'camper' => [1800, 300],
    'car'    => [500,  100],
    'power'  => [
        4  => [0,    0],      /* 4 A is included in the pitch price */
        7  => [600,  200],
        10 => [1000, 200],
    ],
];

const TARIFF_CURRENT = [
    'camper' => [2000, 300],  /* camper / van / caravan: 20 €/24 h, 3 €/h */
    'car'    => [500,  100],  /* unchanged: 1 €/h, max 5 €/24 h */
    'power'  => [
        4  => [0,    0],      /* unchanged: included */
        7  => [500,  200],    /* 5 €/24 h, 2 €/h */
        10 => [1000, 200],    /* 10 €/24 h, 2 €/h */
    ],
];

/**
 * Codes (`Registration Code`) that keep the legacy tariff, normalised for
 * comparison: trimmed and upper-cased. A missing or malformed config file
 * yields an empty list, i.e. "everyone pays the current tariff".
 *
 * @return list<string>
 */
function legacy_registration_codes(): array
{
    static $codes = null;                         /* read the file once per request */
    if ($codes === null) {
        $file  = __DIR__ . '/../config/legacy-registrations.php';
        $list  = is_file($file) ? require $file : [];
        $codes = [];
        if (is_array($list)) {
            foreach ($list as $code) {
                $codes[] = strtoupper(trim((string) $code));
            }
        }
    }
    return $codes;
}

/**
 * The price list that applies to one registration row (from `registrati`).
 *
 * @param array       $reg         needs the 'Registration Code' key (find_active_registration() selects it)
 * @param list<string>|null $legacyCodes  list to test against; null = the real config file.
 *                                 Passing one lets tests run without touching the config.
 * @return array       TARIFF_LEGACY or TARIFF_CURRENT
 */
function tariff_for_registration(array $reg, ?array $legacyCodes = null): array
{
    $legacyCodes = $legacyCodes === null
        ? legacy_registration_codes()
        : array_map(fn($c) => strtoupper(trim((string) $c)), $legacyCodes);

    $code = strtoupper(trim((string) ($reg['Registration Code'] ?? '')));
    if ($code !== '' && in_array($code, $legacyCodes, true)) {
        return TARIFF_LEGACY;
    }
    return TARIFF_CURRENT;
}
