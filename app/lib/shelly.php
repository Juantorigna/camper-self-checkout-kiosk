<?php
/**
 * shelly.php — Opens the exit barrier through the Shelly Cloud Control API.
 *
 * HOW THE BARRIER IS OPENED
 *   The Shelly Plus 1 PM is a relay (a remote-controlled switch). Its output is
 *   wired to the "open" input of the barrier controller. Closing the contacts
 *   for about a second = pressing the "open" button. The barrier controller
 *   itself handles closing, photocells and safety; Shelly only sends the pulse.
 *
 * THE PULSE
 *   The request says "switch ON, and flip back after N seconds"
 *   (`toggle_after`). The relay is therefore never left latched on, even if
 *   this server crashes right after the request.
 *
 * SECRETS
 *   The auth key controls a physical barrier. It is read from db.env on the
 *   server only. It is never logged, never returned to the browser, and the
 *   request goes only to a host that ends in ".shelly.cloud" (so a wrong value
 *   in db.env cannot send the key to a stranger).
 *
 * MODES (SHELLY_MODE in db.env — there is no default, a missing value is an error)
 *   live       real call to the Shelly Cloud
 *   fake       no network; writes "FAKE barrier opened" to the PHP error log
 *   fake-fail  no network; always fails (to test the failure path)
 *
 * API used: Shelly Cloud Control API v2 (marked "beta" by Shelly):
 *   POST https://<server>/v2/devices/api/set/switch?auth_key=<key>
 *   JSON body: {"id": "<device id>", "channel": 0, "on": true, "toggle_after": 1}
 */

declare(strict_types=1);

/**
 * Thrown for every Shelly-related failure (bad configuration, network error,
 * HTTP error, failure flag in the reply). A dedicated class lets checkout.php
 * tell "the barrier did not open" apart from a database problem with
 * `instanceof`, instead of guessing from the message text.
 */
class ShellyException extends RuntimeException
{
}

/**
 * Sends one open-barrier pulse. Returns normally on success; throws on ANY
 * problem. The caller (checkout.php) treats a throw as "barrier did not open".
 *
 * The exception message is for error_log only and never contains the key.
 *
 * @param  array<string,string> $env  result of load_env()
 * @throws ShellyException
 */
function shelly_open_barrier(array $env): void
{
    $mode  = $env['SHELLY_MODE'] ?? '';
    $pulse = (int) ($env['SHELLY_PULSE_SECONDS'] ?? '1');
    if ($pulse < 1 || $pulse > 10) {
        throw new ShellyException('SHELLY_PULSE_SECONDS must be between 1 and 10');
    }

    if ($mode === 'fake') {
        error_log('[shelly] FAKE mode: barrier opened (pulse ' . $pulse . ' s). No real device was contacted.');
        return;
    }

    if ($mode === 'fake-fail') {
        throw new ShellyException('FAKE mode: simulated Shelly failure');
    }

    if ($mode !== 'live') {
        throw new ShellyException('SHELLY_MODE must be live, fake or fake-fail');
    }

    /* ── live ─────────────────────────────────────────────── */
    $server  = strtolower(trim($env['SHELLY_SERVER'] ?? ''));
    $authKey = $env['SHELLY_AUTH_KEY'] ?? '';
    $deviceId = $env['SHELLY_DEVICE_ID'] ?? '';
    $channel  = (int) ($env['SHELLY_CHANNEL'] ?? '0');

    /* Accept "https://shelly-XX-eu.shelly.cloud/" as pasted from the Shelly page. */
    $server = rtrim((string) preg_replace('#^https://#', '', $server), '/');

    if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.shelly\.cloud$/', $server)) {
        throw new ShellyException('SHELLY_SERVER must be a *.shelly.cloud host name');
    }
    if ($authKey === '' || $deviceId === '' || !preg_match('/^[A-Za-z0-9]+$/', $deviceId)) {
        throw new ShellyException('SHELLY_AUTH_KEY / SHELLY_DEVICE_ID missing or invalid');
    }
    if ($channel < 0 || $channel > 3) {
        throw new ShellyException('SHELLY_CHANNEL out of range');
    }

    $url  = 'https://' . $server . '/v2/devices/api/set/switch?auth_key=' . rawurlencode($authKey);
    $body = json_encode([
        'id'           => $deviceId,
        'channel'      => $channel,
        'on'           => true,
        'toggle_after' => $pulse,
    ], JSON_THROW_ON_ERROR);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,                  /* never follow a redirect with the key in the URL */
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO         => dirname(__DIR__) . '/cacert.pem',
        CURLOPT_CONNECTTIMEOUT => 3,                      /* seconds to establish the connection */
        CURLOPT_TIMEOUT        => 8,                      /* seconds for the whole request */
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr  = curl_error($ch);
    /* No curl_close(): since PHP 8.0 $ch is an object that PHP frees by itself when
       the function ends, and calling curl_close() is deprecated as of PHP 8.5. */

    if ($response === false) {
        throw new ShellyException('Shelly request failed: ' . $curlErr);
    }
    if ($status !== 200) {
        throw new ShellyException('Shelly answered HTTP ' . $status);
    }

    /* The cloud answers 200 with a JSON body. If it reports a failure flag, honour it. */
    $json = json_decode((string) $response, true);
    if (is_array($json)) {
        foreach (['isok', 'isOk', 'ok'] as $flag) {
            if (array_key_exists($flag, $json) && $json[$flag] === false) {
                throw new ShellyException('Shelly reported failure: ' . substr((string) $response, 0, 200));
            }
        }
    }
}
