<?php
/**
 * dev/router.php: makes the local PHP server behave like IIS does with the web.config files.
 *
 *   php -S 0.0.0.0:8000 -t . dev/router.php
 *
 * The PHP built-in server ignores web.config. This router READS the same files (the repo
 * root's, main/'s and app/'s) and applies, for each request:
 *   - customHeaders add/remove  -> header() / header_remove()
 *   - hiddenSegments            -> 404 when any URL segment matches
 *   - fileExtensions allowed=false -> 404 for that extension
 * There is NO second copy of the values: edit web.config, restart nothing (read per request).
 *
 * It is an APPROXIMATION of IIS (real IIS answers 404.7 / 404.8, honours <location>, inheritance
 * and locking). The final proof is always "curl -I" against the real host.
 * DEV ONLY: never deploy this file (dev/ is not uploaded).
 */
declare(strict_types=1);

$root    = realpath(__DIR__ . '/..');
$urlPath = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));
$parts   = array_values(array_filter(explode('/', $urlPath), 'strlen'));

/* web.config files that apply: the root one, then one per folder along the path. */
$dirs = [$root];
$walk = $root;
foreach (array_slice($parts, 0, -1) as $seg) {
    $walk .= '/' . $seg;
    if (is_dir($walk)) { $dirs[] = $walk; } else { break; }
}

$denySegments = []; $denyExt = [];
foreach ($dirs as $dir) {
    $file = $dir . '/web.config';
    if (!is_file($file)) { continue; }
    $xml = @simplexml_load_file($file);
    if ($xml === false) { continue; }
    /* XPath returns an empty list for a missing node; property access returns null. */
    foreach ($xml->xpath('//system.webServer/security/requestFiltering/hiddenSegments/add') ?: [] as $a) {
        $denySegments[] = strtolower((string) $a['segment']);
    }
    foreach ($xml->xpath('//system.webServer/security/requestFiltering/fileExtensions/add') ?: [] as $a) {
        if (strtolower((string) $a['allowed']) === 'false') { $denyExt[] = strtolower((string) $a['fileExtension']); }
    }
    foreach ($xml->xpath('//system.webServer/httpProtocol/customHeaders/*') ?: [] as $node) {
        if ($node->getName() === 'add')    { header((string) $node['name'] . ': ' . (string) $node['value']); }
        if ($node->getName() === 'remove') { header_remove((string) $node['name']); }
    }
}

foreach ($parts as $seg) {
    if (in_array(strtolower($seg), $denySegments, true)) { http_response_code(404); echo 'Not found (hidden segment)'; return true; }
}
$last = strtolower((string) end($parts));
$dot  = strrpos($last, '.');
if ($dot !== false && in_array(substr($last, $dot), $denyExt, true)) { http_response_code(404); echo 'Not found (denied extension)'; return true; }

/* PHP scripts: let the built-in server run them; the headers set above are kept.
   Static files: the built-in server would ignore header(), so serve them here. */
$file = realpath($root . $urlPath);
if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
    return false;                                   /* not a file: normal 404 handling */
}
if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php') {
    return false;
}
$types = [
    'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
    'webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2', 'woff' => 'font/woff',
];
header('Content-Type: ' . ($types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($file));
readfile($file);
return true;
