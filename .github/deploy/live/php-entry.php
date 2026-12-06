<?php

// Installed as public_html/__live_laravel__/index.php. Never expose Laravel's
// source, dependencies, configuration or backups through the document root.
header('X-Robots-Tag: noindex, nofollow');
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($host !== 'midiametal.com' || ! is_string($path)
    || ! preg_match('#^/(?:api|sanctum)(?:/|$)#D', $path)) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2).'/.midia-live';
clearstatcache(true);
$release = realpath($root.'/current');
if (! is_string($release)
    || ! preg_match('#^'.preg_quote($root, '#').'/releases/(live-[0-9]{14})$#D', $release, $match)
    || ! is_file($release.'/release.json')) {
    http_response_code(503);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo '{"status":"unavailable"}';
    exit;
}

$manifest = json_decode(file_get_contents($release.'/release.json'), true);
$commit = $manifest['source_commit'] ?? '';
if (($manifest['repository'] ?? null) !== 'Mahmut-Mese/midia-metal'
    || ($manifest['domain'] ?? null) !== 'midiametal.com'
    || ($manifest['release'] ?? null) !== $match[1]
    || ! is_string($commit) || ! preg_match('/^[a-f0-9]{40}$/D', $commit)) {
    http_response_code(503);
    header('Cache-Control: no-store');
    exit;
}

header('X-Midia-Release: '.$match[1]);
header('X-Midia-Commit: '.$commit);
// Internal rewrites must preserve the original API request's base path.
$_SERVER['SCRIPT_FILENAME'] = $release.'/backend/public/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require $release.'/backend/public/index.php';
