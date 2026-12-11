<?php
/**
 * legacy-registrations.php — registrations that keep the OLD price list.
 *
 * Since 20 Nov 2026 every registration is billed with the new tariff, EXCEPT
 * the ones whose code is listed here (reservations made before the change).
 *
 * HOW TO EDIT
 *   Add one code per line, as a quoted string followed by a comma. The code is
 *   the value of the `Registration Code` column of `registrati`. Case and
 *   surrounding spaces are ignored when comparing.
 *   Delete a line once that guest has checked out: the list only ever shrinks.
 *
 * WHY A .php FILE AND NOT A .txt
 *   The web server serves the app/ folder. A .txt here could be downloaded by
 *   anyone who guesses its URL; a .php file is executed instead, and this one
 *   prints nothing, it only returns the list to the code that `require`s it.
 */

declare(strict_types=1);

return [
    /* DEMO VALUES ONLY. In a real deployment, list the codes of reservations
       made before the price change; they keep the old price list. */
    'DEMO00001',
    'DEMO00002',
    'DEMO00003',
];
