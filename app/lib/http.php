<?php
/**
 * http.php — Request/response plumbing shared by every endpoint.
 *
 * Every endpoint starts with api_bootstrap(), which:
 *   1. sends the security headers,
 *   2. sends no CORS permission (same-origin only),
 *   3. answers a browser's OPTIONS "preflight" with 204 and no permission headers,
 *   4. rejects anything that is not POST,
 *   5. rejects bodies that are not declared as JSON (415) or are too big (413).
 * Endpoints then call require_allowed_origin() (after the secret check) and
 * read_json_input(), and finish with json_response().
 */

declare(strict_types=1);

require_once __DIR__ . '/audit.php';

/** Largest request body accepted, in bytes. Real requests are about 50 bytes. */
const MAX_BODY_BYTES = 1024;

/**
 * True if a Content-Type header value is JSON: "application/json", optionally
 * followed by parameters such as "; charset=utf-8". Case-insensitive.
 * Pure function, see dev/test-http.php.
 */
function content_type_is_json(string $header): bool
{
    $mediaType = strtolower(trim(explode(';', $header, 2)[0]));
    return $mediaType === 'application/json';
}

/**
 * True if $origin may call the API.
 *
 * @param list<string> $allowed  origins from ALLOWED_ORIGINS in db.env.
 *        Empty list = the check is off (local development).
 *        An origin is scheme + host + port with NO path and no trailing slash,
 *        e.g. https://kiosk.example.com . Comparison is exact, case-insensitive.
 * @param string       $origin   value of the Origin header; empty = header absent.
 *        A request without an Origin header is not a browser cross-site request
 *        (curl, server-side calls), so it passes this check; the device secret
 *        (auth.php) is what stops those.
 */
function origin_allowed(string $origin, array $allowed): bool
{
    if ($allowed === [] || $origin === '') {
        return true;
    }
    foreach ($allowed as $candidate) {
        if (strcasecmp($origin, trim($candidate)) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Sends a JSON body with the given HTTP status and stops the script.
 * `never` = this function does not return; code after a call is unreachable.
 *
 * @param array<string,mixed> $payload
 */
function json_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Security headers + method / content checks. Call first in every endpoint.
 */
function api_bootstrap(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');

    /* HSTS only when the request really came over HTTPS (browsers ignore it on http, but
       sending it there is wrong). The pages get the same header from main/web.config;
       keep the max-age in step with it. */
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
          || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if ($https) {
        header('Strict-Transport-Security: max-age=86400');
    }

    /* NO CORS headers on purpose. The kiosk pages and this API are served from
       the same origin, so the browser never needs cross-site permission, and no
       other website may call the API from a visitor's browser. A browser's
       cross-site "preflight" (OPTIONS) is answered below WITHOUT any
       Access-Control-* header, which makes the browser refuse the real request. */

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(405, ['error' => 'Method not allowed']);
    }

    /* A cross-site HTML form can send "text/plain" without the browser asking
       permission first (no CORS "preflight"). Demanding application/json closes
       that route: a form cannot send that type. */
    if (!content_type_is_json((string) ($_SERVER['CONTENT_TYPE'] ?? ''))) {
        json_response(415, ['ok' => false, 'error' => 'unsupported_media_type']);
    }

    /* Refuse an oversized body from the declared length before reading anything. */
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY_BYTES) {
        json_response(413, ['ok' => false, 'error' => 'payload_too_large']);
    }
}

/**
 * Refuses a browser request whose Origin header is not on the allowed list.
 * Call right after require_kiosk_auth(). The list is ALLOWED_ORIGINS in db.env
 * (comma-separated); when it is missing or empty the check is off.
 *
 * Which origin to list: the one the BROWSER on the kiosk reports, i.e. the
 * origin of the page it shows (scheme + host + port of KIOSK_URL). If a local
 * proxy sits in front of the kiosk page, that is the proxy's origin.
 *
 * @param array<string,string> $env  result of load_env()
 */
function require_allowed_origin(array $env): void
{
    $allowed = array_values(array_filter(array_map('trim', explode(',', $env['ALLOWED_ORIGINS'] ?? ''))));
    $origin  = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');

    if (!origin_allowed($origin, $allowed)) {
        error_log('[origin] rejected Origin ' . substr($origin, 0, 100));
        audit_refusal($env, 'origin_refused', 'foreign_origin');
        json_response(403, ['ok' => false, 'error' => 'forbidden_origin']);
    }
}

/**
 * Reads the request body and decodes it as a JSON object.
 * Ends the request with HTTP 400 if the body is empty or not JSON.
 *
 * @return array<string,mixed>
 */
function read_json_input(): array
{
    /* Read at most one byte more than the limit: enough to notice an oversized
       body even when the client sent no Content-Length (chunked upload). */
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);

    if ($raw !== false && strlen($raw) > MAX_BODY_BYTES) {
        json_response(413, ['ok' => false, 'error' => 'payload_too_large']);
    }

    if ($raw === false || $raw === '') {
        json_response(400, ['error' => 'Empty request body']);
    }

    $input = json_decode($raw, true);

    if (!is_array($input)) {
        json_response(400, ['error' => 'Invalid JSON']);
    }

    return $input;
}
