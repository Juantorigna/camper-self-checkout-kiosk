<?php
/**
 * Unit checks for the pure helpers in app/lib/http.php. No server, no DB.
 * Run: php dev/test-http.php     (exit code 0 = all pass)
 */
declare(strict_types=1);
require __DIR__ . '/../app/lib/http.php';

$failures = 0;
function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) { $failures++; }
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label,
           $ok ? '' : "  (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")");
}

/* ── Content-Type ── */
check('application/json',                 content_type_is_json('application/json'), true);
check('with charset parameter',           content_type_is_json('application/json; charset=utf-8'), true);
check('upper case and spaces',            content_type_is_json('  Application/JSON ;charset=UTF-8'), true);
check('text/plain (form post trick)',     content_type_is_json('text/plain'), false);
check('form-urlencoded',                  content_type_is_json('application/x-www-form-urlencoded'), false);
check('multipart form',                   content_type_is_json('multipart/form-data; boundary=x'), false);
check('missing header',                   content_type_is_json(''), false);
check('lookalike application/jsonx',      content_type_is_json('application/jsonx'), false);
check('lookalike text/json',              content_type_is_json('text/json'), false);
check('json only inside a parameter',     content_type_is_json('text/plain; x=application/json'), false);

/* ── Origin allowlist ── */
$allowed = ['https://kiosk.example.com', 'http://localhost'];
check('listed origin',                    origin_allowed('https://kiosk.example.com', $allowed), true);
check('second listed origin',             origin_allowed('http://localhost', $allowed), true);
check('case-insensitive',                 origin_allowed('HTTPS://KIOSK.EXAMPLE.COM', $allowed), true);
check('other site',                       origin_allowed('https://evil.example.com', $allowed), false);
check('same host, other scheme',          origin_allowed('http://kiosk.example.com', $allowed), false);
check('same host, other port',            origin_allowed('https://kiosk.example.com:8443', $allowed), false);
check('prefix trick',                     origin_allowed('https://kiosk.example.com.evil.com', $allowed), false);
check('"null" origin (sandboxed pages)',  origin_allowed('null', $allowed), false);
check('no Origin header passes',          origin_allowed('', $allowed), true);
check('empty allowlist = check off',      origin_allowed('https://evil.example.com', []), true);
check('limit constant is 1 KB',           MAX_BODY_BYTES, 1024);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
