<?php
/**
 * health.php — "Can the kiosk's server and database be reached?"
 *
 * POST (any body, e.g. {}) → 200 {"ok":true} when PHP runs and the database
 * answers, 503 {"ok":false} otherwise.
 *
 * WHO CALLS IT: KioskUtils.initConnectionMonitor() (main/js/utils.js) every few
 * seconds on every kiosk screen, and KioskUtils.ensureOnline() right before the
 * screen that opens the barrier. When it fails, the kiosk shows a full-screen
 * "connection problem, please go to the reception" card.
 *
 * It returns no data about guests or configuration: only ok true/false.
 * The real cause goes to error_log, never to the browser.
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/backendGate.php';
require_once __DIR__ . '/../lib/auth.php';

api_bootstrap();

/* The monitor also proves the kiosk's secret works: a wrong or missing
   X-Kiosk-Key shows the "connection problem" card, which surfaces a
   misconfigured Pi at once. */
try {
    $env = load_env();
} catch (Throwable $e) {
    error_log('[health.php] ' . $e->getMessage());
    json_response(503, ['ok' => false]);
}
require_kiosk_auth($env);
require_allowed_origin($env);

try {
    $pdo = connect_db($env);
    $pdo->query('SELECT 1');
} catch (Throwable $e) {
    error_log('[health.php] ' . $e->getMessage());
    json_response(503, ['ok' => false]);
}

json_response(200, ['ok' => true]);
