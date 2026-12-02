<?php

declare(strict_types=1);

// Never bootstrap Laravel or read .env: this helper can only touch the browser
// launcher's disposable SQLite database, while real HTTP throttles stay enabled.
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
    throw new RuntimeException('Refusing to reset rate limits outside an isolated E2E SQLite database.');
}
$prefix = 'midia-e2e-'.basename($runDir).'-';
if (($runtime['cachePrefix'] ?? null) !== $prefix) {
    throw new RuntimeException('The E2E cache prefix does not match its database.');
}

$connection = new PDO('sqlite:'.$database, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
$connection->beginTransaction();
$timers = $connection->prepare('SELECT key FROM cache WHERE key LIKE ?');
$timers->execute([$prefix.'%:timer']);
$keys = $timers->fetchAll(PDO::FETCH_COLUMN);
$delete = $connection->prepare('DELETE FROM cache WHERE key = ? OR key = ?');
foreach ($keys as $key) {
    // Laravel pairs each hashed limiter counter with a :timer entry. Leave
    // unrelated caches, sessions and persisted test records untouched.
    if (preg_match('/^'.preg_quote($prefix, '/').'[a-f0-9]{32}(?:[a-f0-9]{8})?:timer$/', $key)) {
        $delete->execute([$key, substr($key, 0, -6)]);
    }
}
$connection->commit();
