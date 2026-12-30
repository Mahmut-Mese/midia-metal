<?php

declare(strict_types=1);

use App\Models\AdminUser;
use Illuminate\Contracts\Console\Kernel;

[$database] = require __DIR__.'/e2e-database.php';
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || realpath(getenv('DB_DATABASE')) !== $database || getenv('DB_URL') !== '') {
    throw new RuntimeException('Admin fixtures require the disposable browser test environment.');
}

$key = file_get_contents(dirname($database).'/.env.e2e-key');
if (! str_starts_with($key, 'base64:') || strlen(base64_decode(substr($key, 7), true)) !== 32) {
    throw new RuntimeException('The browser test launcher key is unavailable.');
}
$_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = $key;
$backend = dirname(__DIR__, 2).'/backend';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = (new AdminUser)->getConnection();
if (! $app->environment('testing') || $connection->getDriverName() !== 'sqlite'
    || realpath($connection->getDatabaseName()) !== $database || config('app.key') !== $key) {
    throw new RuntimeException('The Laravel fixture environment does not match the browser test launcher.');
}

$role = $argv[2] ?? null;
if (! in_array($role, AdminUser::JOBS, true)) {
    throw new RuntimeException('A valid staff role is required.');
}
$email = 'staff-'.bin2hex(random_bytes(10)).'@example.test';
$password = bin2hex(random_bytes(20)).'!';
$invited = ($argv[1] ?? '') === 'invited';
$pending = $invited || ($argv[1] ?? '') === 'pending';
$activationCode = $pending ? bin2hex(random_bytes(16)) : null;
$secret = $pending ? null : bin2hex(random_bytes(20));
AdminUser::forceCreate([
    'name' => 'Browser test user', 'email' => $email, 'password' => $password,
    'role' => 'admin', 'job_role' => $role, 'password_changed_at' => $pending ? null : now(),
    'invitation_pending' => $invited,
    'mfa_secret' => $secret, 'mfa_last_step' => $pending ? null : 0,
    'mfa_activation_hash' => $pending ? hash('sha256', $activationCode) : null,
    'mfa_activation_expires_at' => $pending ? now()->addMinutes(10) : null,
]);

// Stdout is consumed through a private pipe by the current Playwright test.
echo json_encode(compact('email', 'password', $pending ? 'activationCode' : 'secret'), JSON_THROW_ON_ERROR);
