<?php

declare(strict_types=1);

// Never bootstrap Laravel or read .env: this helper can only touch the browser
// launcher's disposable SQLite database, while real HTTP throttles stay enabled.
[$database, $prefix] = require __DIR__.'/e2e-database.php';

$connection = new PDO('sqlite:'.$database, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
$connection->beginTransaction();
$timers = $connection->prepare('SELECT key FROM cache WHERE key LIKE ?');
$timers->execute([$prefix.'%:timer']);
$keys = $timers->fetchAll(PDO::FETCH_COLUMN);
$delete = $connection->prepare('DELETE FROM cache WHERE key = ? OR key = ?');
foreach ($keys as $key) {
    // The MFA and activation routes prepend their name to the hashed IP. Leave
    // unrelated caches, sessions and persisted test records untouched.
    if (preg_match('/^'.preg_quote($prefix, '/').'(?:(?:mfa|activation):)?[a-f0-9]{32}(?:[a-f0-9]{8})?:timer$/', $key)) {
        $delete->execute([$key, substr($key, 0, -6)]);
    }
}
$connection->commit();
