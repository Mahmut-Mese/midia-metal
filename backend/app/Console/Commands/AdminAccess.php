<?php

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Security\AdminActivation;
use App\Security\AdminAudit;
use App\Security\AdminPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;

final class AdminAccess extends Command
{
    protected $signature = 'admin:access
        {action : status, add, assign, email, enrol, recover or disable}
        {id? : Numeric ID of an existing admin}
        {job? : manager, catalogue, fulfilment or content}';

    protected $description = 'Manage individual staff access from a trusted private terminal';

    public function handle(): int
    {
        $action = $this->argument('action');
        if ($action === 'status') {
            $this->table(['ID', 'Job', 'Authenticator', 'Password'], AdminUser::orderBy('id')->get()->map(
                fn (AdminUser $admin) => [
                    $admin->id, $admin->job_role ?: 'unassigned',
                    $admin->mfa_last_step !== null ? 'enrolled' : 'pending',
                    $admin->needsPasswordChange() ? 'change required' : 'current',
                ])->all());

            return self::SUCCESS;
        }
        if (! $this->input->isInteractive()) {
            $this->error('Use an interactive private terminal for access changes.');

            return self::FAILURE;
        }
        if ($action === 'add') {
            $name = trim((string) $this->ask('Full name'));
            $email = trim((string) $this->ask('Individual work email'));
            if ($name === '' || mb_strlen($name) > 255 || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
                || AdminUser::where('email', $email)->exists()) {
                $this->error('A name and unique valid email are required.');

                return self::INVALID;
            }
            // Log-only QA and local environments have no safe reset mailbox.
            $temporary = null;
            if (app()->environment('local', 'qa', 'testing')) {
                $temporary = $this->secret('Temporary password for the named user');
                $confirmation = $this->secret('Confirm the temporary password');
                if (Validator::make(['password' => $temporary, 'password_confirmation' => $confirmation],
                    ['password' => AdminPassword::rules()])->fails()) {
                    $this->error('Use matching passwords with at least 12 characters and a symbol, up to 72 bytes.');

                    return self::INVALID;
                }
            }
            $id = DB::transaction(function () use ($email, $name, $temporary) {
                $admin = AdminUser::create(['name' => $name, 'email' => $email,
                    'password' => $temporary ?? (bin2hex(random_bytes(32)).'!'), 'role' => 'admin']);
                AdminAudit::record('admin.added', $admin->id);

                return $admin->id;
            });
            $this->info("Created admin ID $id. Assign a job before enrolment.");
            if ($temporary === null) {
                $this->line('The user must set a password via Forgot password before enrolment.');
            }

            return self::SUCCESS;
        }
        $id = $this->argument('id');
        $job = $this->argument('job');
        if (! ctype_digit((string) $id) || ! in_array($action, ['assign', 'email', 'enrol', 'recover', 'disable'], true)
            || ($action === 'assign' && ! in_array($job, AdminUser::JOBS, true))) {
            $this->error('Provide a valid action, numeric ID and, when assigning access, a valid job.');

            return self::INVALID;
        }
        $account = AdminUser::find($id);
        if (! $account) {
            $this->error('Unknown admin ID.');

            return self::INVALID;
        }
        $this->line('Account #'.$account->id.'  '.htmlspecialchars($account->email));
        $this->warn('This revokes all sessions and pending sign-ins. Recovery and disabling also remove all existing factors.');
        $change = $action === 'assign' ? "assign $job" : $action;
        if (! $this->confirm("Have you verified this person and authorised $change for this account?")) {
            return self::FAILURE;
        }

        return DB::transaction(function () use ($action, $id, $job, $account) {
            $admin = AdminUser::lockForUpdate()->findOrFail($id);
            if ($account->email !== $admin->email) {
                $this->error('The account changed. Verify the identity again.');

                return self::FAILURE;
            }
            if (in_array($action, ['email', 'enrol'], true) && $admin->mfa_last_step !== null) {
                $this->error('Already enrolled. Use recover only after verifying the lost device report.');

                return self::FAILURE;
            }
            if (in_array($action, ['email', 'enrol', 'recover'], true) && ($admin->disabled_at || ! in_array($admin->job_role, AdminUser::JOBS, true))) {
                $this->error('Assign a job first.');

                return self::FAILURE;
            }
            if ($admin->invitation_pending && in_array($action, ['enrol', 'recover'], true)) {
                $this->error('Use the email action to send a new invitation.');

                return self::FAILURE;
            }
            $admin->tokens()->delete();
            Password::broker('admin_users')->deleteToken($admin);
            $admin->clearChallenge();
            if ($action === 'email') {
                AdminActivation::send($admin);
                $this->info('Activation email sent. The link expires in 15 minutes.');

                return self::SUCCESS;
            }
            $admin->mfa_activation_hash = null;
            $admin->mfa_activation_expires_at = null;
            if ($action === 'assign') {
                if ($admin->disabled_at) {
                    $admin->disabled_at = null;
                    $admin->invitation_pending = true;
                }
                $admin->job_role = $job;
            } else {
                $admin->mfa_secret = null;
                $admin->mfa_last_step = null;
                $admin->mfa_recovery_hashes = null;
                if ($action === 'disable') {
                    $admin->job_role = null;
                    $admin->disabled_at = now();
                    $admin->invitation_pending = false;
                    $admin->password = bin2hex(random_bytes(32)).'!';
                    $admin->password_changed_at = null;
                } else {
                    if ($action === 'recover') {
                        $admin->password_changed_at = null;
                    }
                    $code = bin2hex(random_bytes(16));
                    $admin->mfa_activation_hash = hash('sha256', $code);
                    $admin->mfa_activation_expires_at = now()->addMinutes(15);
                }
            }
            $admin->save();
            AdminAudit::record('admin.'.$action, $admin->id, ['job_role' => $admin->job_role]);
            if (isset($code)) {
                DB::afterCommit(function () use ($code) {
                    $this->warn('Give this single-use activation code directly to the verified user. It expires in 15 minutes.');
                    $this->line($code);
                });
            }

            return self::SUCCESS;
        });
    }
}
