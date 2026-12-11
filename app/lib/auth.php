<?php
/**
 * auth.php — "Is this request really from our kiosk?"
 *
 * THE IDEA
 *   The kiosk (the Pi) and the server share ONE long random secret. The Pi
 *   sends it in the HTTP header `X-Kiosk-Key` on every request (a small nginx
 *   on the Pi adds it, because Chromium cannot add headers itself). The server
 *   accepts a request only if the secret is right. Anyone else on the internet
 *   gets 401 and no data, so plate + key cannot be guessed from outside.
 *
 * WHAT THE SERVER STORES
 *   Not the secret, only its SHA-256 hash, in db.env as KIOSK_SECRET_HASH.
 *   If db.env leaks, the hash alone cannot be used to authenticate: a hash
 *   cannot be turned back into the secret. (dev/make-kiosk-secret.php
 *   generates both values.)
 *
 *   A fast hash like SHA-256 is right HERE because the secret is 256 random
 *   bits, so guessing it is impossible whatever the hash speed. For a human
 *   password you would use password_hash() instead (deliberately slow).
 *
 * WHY hash_equals()
 *   A plain `===` stops at the first differing character, so the response
 *   time leaks how many leading characters were right ("timing attack").
 *   hash_equals() always takes the same time.
 *
 * THE DEV SWITCH
 *   KIOSK_AUTH_MODE=off in db.env skips the check, so you can test from a
 *   normal browser on the PC. It is honoured ONLY when the request comes from
 *   this machine or a private network address (127.x, 10.x, 172.16-31.x,
 *   192.168.x). On a public server every request comes from a public address,
 *   so a forgotten "off" there does nothing: the check stays on.
 *
 * FAIL CLOSED
 *   If auth is required and KIOSK_SECRET_HASH is missing, every request is
 *   refused (500). A missing setting must never mean "open to everyone".
 */

declare(strict_types=1);

require_once __DIR__ . '/audit.php';

/**
 * True if $given, hashed with SHA-256, equals the stored hash.
 * Pure function (no globals): easy to test, see dev/test-auth.php.
 */
function kiosk_secret_matches(string $given, string $storedHashHex): bool
{
    if ($given === '' || $storedHashHex === '') {
        return false;
    }
    return hash_equals(strtolower($storedHashHex), hash('sha256', $given));
}

/**
 * True if KIOSK_AUTH_MODE=off may be honoured for a request from $remoteAddr.
 * Only loopback and private ranges qualify; a public address or an
 * unparseable one never does.
 */
function kiosk_auth_off_allowed(string $remoteAddr): bool
{
    if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    /* FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE make the filter FAIL for private
       and reserved (loopback included) addresses; failing here = "is local". */
    $isPublic = filter_var(
        $remoteAddr,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) !== false;
    return !$isPublic;
}

/**
 * Call right after load_env() in every endpoint, BEFORE reading the body or
 * touching the database. Ends the request itself when the check fails.
 *
 * @param array<string,string> $env  result of load_env()
 */
function require_kiosk_auth(array $env): void
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

    if (($env['KIOSK_AUTH_MODE'] ?? '') === 'off' && kiosk_auth_off_allowed($remote)) {
        return;
    }

    $storedHash = $env['KIOSK_SECRET_HASH'] ?? '';
    if (!preg_match('/^[0-9a-f]{64}$/i', $storedHash)) {
        error_log('[auth] KIOSK_SECRET_HASH missing or malformed in db.env: refusing all requests');
        json_response(500, ['ok' => false, 'error' => 'server_error']);
    }

    $given = (string) ($_SERVER['HTTP_X_KIOSK_KEY'] ?? '');
    if (!kiosk_secret_matches($given, $storedHash)) {
        /* Log who knocked, never the value they sent. */
        error_log('[auth] rejected request from ' . $remote . ' (missing or wrong X-Kiosk-Key)');
        audit_refusal($env, 'auth_failed', $given === '' ? 'no_key' : 'wrong_key');
        json_response(401, ['ok' => false, 'error' => 'unauthorized']);
    }
}
