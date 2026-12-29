<?php

declare(strict_types=1);

// The CLI fixtures share exactly one launcher-owned, disposable SQLite database.
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('E2E helpers are CLI only.');
}
$output = realpath(dirname(__DIR__, 2).'/output/e2e');
if ($output === false) {
    throw new RuntimeException('The isolated E2E output directory is missing.');
}
$runtime = json_decode(file_get_contents($output.'/runtime.json'), true, flags: JSON_THROW_ON_ERROR);
$database = realpath($runtime['database'] ?? '');
$runDir = $database === false ? '' : dirname($database);
if ($database === false || basename($database) !== 'database.sqlite'
    || dirname($runDir) !== $output || ! preg_match('/^run-[A-Za-z0-9]+$/', basename($runDir))
    || file_get_contents($database, false, null, 0, 16) !== "SQLite format 3\0") {
    throw new RuntimeException('Refusing access outside an isolated E2E SQLite database.');
}
$prefix = 'midia-e2e-'.basename($runDir).'-';
if (($runtime['cachePrefix'] ?? null) !== $prefix) {
    throw new RuntimeException('The E2E cache prefix does not match its database.');
}

return [$database, $prefix];
