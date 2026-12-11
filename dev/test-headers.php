<?php
/**
 * Checks for the web.config files (safetyInstructions item 10). No database, no HTTP.
 *
 * Run (PowerShell, repo folder):   php dev/test-headers.php   (exit code 0 = all pass)
 *
 * The live check (headers really sent, forbidden paths really refused) is in dev/test-api.sh
 * and, on the real host, "curl -I" (see dev/README.md).
 */
declare(strict_types=1);

$failures = 0;
function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) { $failures++; }
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label,
           $ok ? '' : "  (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")");
}
function yes(string $label, bool $cond): void { check($label, $cond, true); }

$root = realpath(__DIR__ . '/..');
$load = function (string $rel) use ($root) {
    $xml = simplexml_load_file($root . '/' . $rel);
    if ($xml === false) { echo "FAIL  $rel is not well-formed XML\n"; exit(1); }
    return $xml;
};
$rootCfg = $load('web.config');
$mainCfg = $load('main/web.config');
$appCfg  = $load('app/web.config');
check('all three web.config files are well-formed XML', true, true);

/* ── main/web.config: the page headers ── */
$h = [];
foreach ($mainCfg->{'system.webServer'}->httpProtocol->customHeaders->add as $a) { $h[(string) $a['name']] = (string) $a['value']; }

check('X-Content-Type-Options',  $h['X-Content-Type-Options'] ?? null, 'nosniff');
check('X-Frame-Options',         $h['X-Frame-Options'] ?? null, 'DENY');
check('Referrer-Policy',         $h['Referrer-Policy'] ?? null, 'no-referrer');
yes('Permissions-Policy denies camera, microphone, geolocation',
    isset($h['Permissions-Policy']) && str_contains($h['Permissions-Policy'], 'camera=()')
    && str_contains($h['Permissions-Policy'], 'microphone=()') && str_contains($h['Permissions-Policy'], 'geolocation=()'));
yes('HSTS has a max-age',        isset($h['Strict-Transport-Security']) && (bool) preg_match('/^max-age=\d+$/', $h['Strict-Transport-Security']));
yes('HSTS has no includeSubDomains (the main site shares the domain)', !str_contains($h['Strict-Transport-Security'] ?? '', 'includeSubDomains'));
yes('HSTS has no preload',       !str_contains($h['Strict-Transport-Security'] ?? '', 'preload'));

/* ── file types: IIS serves only extensions that have a MIME type ──
   The host answered 404 for bar.webp (2026-12-01): .webp was not mapped. Every extension used in
   main/ must be known to the host (list below, checked on the host) or mapped in main/web.config. */
$mapped = [];
if (isset($mainCfg->{'system.webServer'}->staticContent->mimeMap)) {
    foreach ($mainCfg->{'system.webServer'}->staticContent->mimeMap as $m) { $mapped[strtolower(ltrim((string) $m['fileExtension'], '.'))] = (string) $m['mimeType']; }
}
check('.webp is mapped to image/webp in main/web.config', $mapped['webp'] ?? null, 'image/webp');
$iisKnown = ['html', 'css', 'js', 'json', 'png', 'jpg', 'jpeg', 'woff2', 'txt'];
$unknown = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/main', FilesystemIterator::SKIP_DOTS)) as $f) {
    $ext = strtolower($f->getExtension());
    if ($f->getFilename() === 'web.config' || $ext === 'config') { continue; }
    if (!in_array($ext, $iisKnown, true) && !isset($mapped[$ext])) { $unknown[$ext] = true; }
}
check('every file type in main/ is known to the host or mapped', array_keys($unknown), []);

/* ── the CSP header ── */
$parse = function (string $csp): array {
    $d = [];
    foreach (array_filter(array_map('trim', explode(';', $csp))) as $dir) {
        $bits = preg_split('/\s+/', $dir);
        $d[array_shift($bits)] = $bits;
    }
    return $d;
};
$csp = $parse($h['Content-Security-Policy'] ?? '');
check('CSP default-src is none',       $csp['default-src'] ?? null, ["'none'"]);
check('CSP script-src is self only',   $csp['script-src'] ?? null, ["'self'"]);
check("CSP frame-ancestors is none",   $csp['frame-ancestors'] ?? null, ["'none'"]);
check('CSP form-action is none',       $csp['form-action'] ?? null, ["'none'"]);
check('CSP base-uri is none',          $csp['base-uri'] ?? null, ["'none'"]);
check('CSP connect-src is self',       $csp['connect-src'] ?? null, ["'self'"]);
yes("CSP has no 'unsafe-inline'/'unsafe-eval'/wildcard",
    !preg_match("/unsafe-inline|unsafe-eval|\\*/", $h['Content-Security-Policy'] ?? ''));

/* Every page's own meta policy must be no WIDER than the header, or the header would
   silently be the stricter one and break the page; and the header must not be wider than
   the union of what the pages need. */
$union = [];
foreach (glob($root . '/main/html/*.html') as $page) {
    $html = (string) file_get_contents($page);
    preg_match('/<meta http-equiv="Content-Security-Policy"\s+content="([^"]+)"/', $html, $m);
    yes(basename($page) . ' has a CSP meta tag', isset($m[1]));
    foreach ($parse($m[1] ?? '') as $dir => $vals) {
        foreach ($vals as $v) { $union[$dir][$v] = true; }
        foreach ($vals as $v) {
            yes(basename($page) . " meta $dir '$v' is allowed by the header", in_array($v, $csp[$dir] ?? [], true));
        }
    }
}
foreach ($csp as $dir => $vals) {
    if ($dir === 'frame-ancestors') { continue; }       /* only the header can carry it */
    foreach ($vals as $v) {
        yes("header $dir '$v' is needed by at least one page", isset($union[$dir][$v]));
    }
}

/* ── no outside hosts, self-hosted fonts (item 11) ── */
foreach (glob($root . '/main/html/*.html') as $page) {
    $html = (string) file_get_contents($page);
    /* Any absolute URL in an attribute that loads something (comments are not attributes). */
    yes(basename($page) . ' loads nothing from an outside host',
        !preg_match('/\b(?:src|href)="https?:\/\//i', $html));
    yes(basename($page) . ' links ../css/fonts.css', str_contains($html, 'href="../css/fonts.css"'));
}
yes('CSP style-src and font-src name no outside host',
    ($csp['style-src'] ?? []) === ["'self'"] && ($csp['font-src'] ?? []) === ["'self'"]);
$fontsCss = (string) file_get_contents($root . '/main/css/fonts.css');
preg_match_all("/url\('([^']+)'\)/", $fontsCss, $fm);
yes('fonts.css names 4 font files', count($fm[1]) === 4);
foreach ($fm[1] as $rel) {
    $f = $root . '/main/css/' . $rel;
    yes("font file exists and is WOFF2: $rel", is_file($f) && file_get_contents($f, false, null, 0, 4) === 'wOF2');
}
yes('OFL license texts travel with the fonts',
    is_file($root . '/main/fonts/OFL-DM-Sans.txt') && is_file($root . '/main/fonts/OFL-DM-Serif-Display.txt'));
$policy = (string) file_get_contents($root . '/pi/files/chromium-policy.json');
yes('Pi Chromium allowlist names no Google host', !str_contains($policy, 'google') && !str_contains($policy, 'gstatic'));

/* ── request filtering ── */
$segs = function ($cfg): array {
    $o = [];
    foreach ($cfg->{'system.webServer'}->security->requestFiltering->hiddenSegments->add ?? [] as $a) { $o[] = (string) $a['segment']; }
    return $o;
};
foreach (['.git', 'dev', 'pi'] as $s) { yes("root hides segment $s", in_array($s, $segs($rootCfg), true)); }
foreach (['vendor', 'lib', 'config'] as $s) { yes("app hides segment $s", in_array($s, $segs($appCfg), true)); }
yes('app does NOT hide api (the endpoints must stay reachable)', !in_array('api', $segs($appCfg), true));
yes('root does NOT hide main or app', !in_array('main', $segs($rootCfg), true) && !in_array('app', $segs($rootCfg), true));

$exts = [];
foreach ($rootCfg->{'system.webServer'}->security->requestFiltering->fileExtensions->add as $a) {
    if ((string) $a['allowed'] === 'false') { $exts[] = (string) $a['fileExtension']; }
}
foreach (['.md', '.sql', '.sh', '.pem'] as $e) { yes("root denies extension $e", in_array($e, $exts, true)); }
yes('root does NOT deny .php, .json, .js, .css, .html',
    array_intersect($exts, ['.php', '.json', '.js', '.css', '.html', '.webp', '.png', '.svg']) === []);

check('directory browsing is off', (string) $rootCfg->{'system.webServer'}->directoryBrowse['enabled'], 'false');
check('X-Powered-By is removed under app/', (string) $appCfg->{'system.webServer'}->httpProtocol->customHeaders->remove['name'], 'X-Powered-By');

/* ── the API's own headers (PHP) must not be duplicated by main/web.config ── */
yes('main/web.config does not cover app/ (no duplicate headers): it sits in main/', is_file($root . '/main/web.config') && !is_file($root . '/app/api/web.config'));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
