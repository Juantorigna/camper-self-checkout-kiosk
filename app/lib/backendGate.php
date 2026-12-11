<?php
/**
 * backendGate.php — Configuration and database connection (shared by every endpoint).
 *
 * WHY A SHARED FILE
 *   lookup.php and checkout.php both need the same two things: read secrets
 *   from `db.env`, and open a PDO connection. Keeping one copy means a fix
 *   (or a new setting) is made once.
 *
 * WHAT IS IN db.env
 *   DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS      database
 *   SHELLY_MODE, SHELLY_SERVER, SHELLY_AUTH_KEY,
 *   SHELLY_DEVICE_ID, SHELLY_CHANNEL, SHELLY_PULSE_SECONDS     barrier (see shelly.php)
 *   KIOSK_SECRET_HASH, KIOSK_AUTH_MODE                          kiosk authentication (see auth.php)
 *   ALLOWED_ORIGINS                                             browser Origin allowlist (see http.php)
 *   The file lives OUTSIDE the web root and is never committed.
 */

declare(strict_types=1);

/**
 * Reads db.env into an associative array.
 *
 * Location: the DB_ENV_PATH environment variable if set (local development),
 * otherwise three directories above app/lib/ (production, outside the web root).
 *
 * @return array<string,string>
 * @throws RuntimeException if the file is missing or unreadable. The message is
 *         for error_log only; callers must never send it to the browser.
 */
function load_env(): array
{
    $path = realpath(getenv('DB_ENV_PATH') ?: dirname(__DIR__, 3) . '/db.env');

    if ($path === false || !is_file($path)) {
        throw new RuntimeException('db.env not found');
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException('Could not read db.env');
    }

    $vars = [];
    foreach ($lines as $line) {
        $line = trim($line);
        /* Skip comments and lines without "=" */
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $vars[trim(substr($line, 0, $eq))] = trim(substr($line, $eq + 1));
    }

    return $vars;
}

/**
 * Opens the PDO connection described by the DB_* settings.
 *
 * Options, and why:
 *   ERRMODE_EXCEPTION   every SQL error throws, so a transaction can roll back
 *   FETCH_ASSOC         rows come back keyed by column name
 *   EMULATE_PREPARES=0  the database itself parses the query, so user input can
 *                       never be interpreted as SQL (real prepared statements)
 *   TIMEOUT=5           give up connecting after 5 s instead of hanging
 *
 * @param  array<string,string> $env  result of load_env()
 * @throws RuntimeException  incomplete settings
 * @throws PDOException      the server refused or could not be reached
 */
function connect_db(array $env): PDO
{
    $host = $env['DB_HOST'] ?? '';
    $name = $env['DB_NAME'] ?? '';
    $user = $env['DB_USER'] ?? '';
    $pass = $env['DB_PASS'] ?? '';
    $port = $env['DB_PORT'] ?? '3306';

    if ($host === '' || $name === '' || $user === '' || $pass === '') {
        throw new RuntimeException('Incomplete DB credentials in db.env');
    }

    $dsn = 'mysql:host=' . $host . ';port=' . (int) $port . ';dbname=' . $name . ';charset=utf8mb4';

    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,       /* seconds to wait for the server: never hang a guest */
    ]);
}
