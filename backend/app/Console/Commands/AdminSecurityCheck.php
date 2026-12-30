<?php

namespace App\Console\Commands;

use App\Models\AdminUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class AdminSecurityCheck extends Command
{
    protected $signature = 'admin:security-check';

    protected $description = 'Read-only checks of deployed admin controls without displaying secrets or personal data';

    public function handle(): int
    {
        $this->line('Application checks only. Confirm hosting, staff permissions and incident procedures separately.');
        $ok = true;
        $check = function (string $label, bool $passed) use (&$ok) {
            $this->line(($passed ? 'PASS    ' : 'REVIEW  ').$label);
            $ok = $ok && $passed;
        };
        $check('Hosted environment with debug disabled', app()->environment('qa', 'production') && ! config('app.debug'));
        foreach (['app.url', 'app.frontend_url'] as $setting) {
            $url = config($setting);
            $check($setting.' uses HTTPS', is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
                && parse_url($url, PHP_URL_SCHEME) === 'https');
        }
        foreach (['Environment file' => app()->environmentFilePath(), 'Cached configuration' => app()->getCachedConfigPath()] as $label => $path) {
            if (! file_exists($path)) {
                $this->line('SKIP    '.$label.' absent. Verify secrets supplied by the host separately.');

                continue;
            }
            $real = realpath($path);
            $public = realpath(public_path());
            $mode = fileperms($path);
            $check($label.' private and outside the public directory', $real && $public && is_file($path)
                && ! str_starts_with($real, $public.DIRECTORY_SEPARATOR) && $mode !== false && ($mode & 0077) === 0);
        }
        try {
            $ready = Schema::hasColumns('admin_users', ['job_role', 'mfa_last_step', 'mfa_secret', 'password_changed_at'])
                && Schema::hasTable('admin_password_reset_tokens') && Schema::hasTable('audit_logs');
            $check('Admin security and audit tables present', $ready);
            if (! $ready) {
                return self::FAILURE;
            }
            $active = AdminUser::whereNotNull('job_role')->get();
            $check('Enrolled Super Admin available', $active->contains(fn ($user) => $user->job_role === AdminUser::SUPER_ADMIN
                && ! $user->disabled_at && ! $user->invitation_pending && $user->mfa_last_step !== null));
            $check('Assigned accounts have known roles and current passwords', $active->isNotEmpty() && $active->every(
                fn ($user) => in_array($user->job_role, AdminUser::JOBS, true) && ! $user->needsPasswordChange()
            ));
            $check('Assigned accounts have readable encrypted authenticator keys', $active->isNotEmpty() && $active->every(
                fn ($user) => $user->mfa_last_step !== null && preg_match('/^[0-9a-f]{40}$/D', (string) $user->mfa_secret)
            ));
            $check('Administrator sign-in recorded', DB::table('audit_logs')->where('action', 'admin.login')->exists());
        } catch (Throwable) {
            $this->error('Unable to verify database or encryption. Check the migration and server key privately.');

            return self::FAILURE;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
