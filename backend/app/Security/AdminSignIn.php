<?php

namespace App\Security;

use App\Models\AdminUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class AdminSignIn
{
    public const PROFILE = ['id', 'name', 'email', 'role', 'job_role'];

    private const CHALLENGE = ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'];

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        $admin = AdminUser::where('email', $data['email'])->first();
        if (! $admin || $admin->disabled_at || $admin->invitation_pending || ! Hash::check($data['password'], $admin->password)) {
            AdminAudit::record('admin.login_failed', $admin?->id);
            throw ValidationException::withMessages(['email' => ['The provided credentials are incorrect.']]);
        }

        return DB::transaction(function () use ($admin) {
            $current = AdminUser::lockForUpdate()->findOrFail($admin->id);
            abort_unless(hash_equals($admin->password, $current->password) && ! $current->disabled_at && ! $current->invitation_pending, 410, 'Sign in again.');
            $current->clearChallenge();
            $step = $current->mfa_last_step === null ? 'activation' : 'verify';
            AdminAudit::record('admin.password_verified', $current->id);

            if ($step === 'activation') {
                if ($current->canEnrol() && ! $current->hasActivationCode()) {
                    AdminActivation::send($current);
                }

                return $this->challenge($current, $step, [
                    'activation_allowed' => $current->canEnrol(),
                    'activation_sent' => $current->canEnrol() && $current->hasActivationCode(),
                ]);
            }

            return $this->challenge($current, $step);
        });
    }

    public function sendActivation(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => self::CHALLENGE]);

        return DB::transaction(function () use ($data) {
            $admin = $this->pending($data['challenge']);
            abort_if($admin->invitation_pending, 403, 'Ask a Super Admin for a new invitation.');
            AdminActivation::send($admin);

            return response()->json(['message' => 'Check your email for a new activation link and code.']);
        });
    }

    public function acceptInvite(Request $request): JsonResponse
    {
        $data = $request->validate(['activation_code' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D']]);

        return DB::transaction(function () use ($data) {
            $digest = hash('sha256', $data['activation_code']);
            $admin = AdminUser::where('mfa_activation_hash', $digest)->where('invitation_pending', true)
                ->lockForUpdate()->first();
            abort_unless($admin && $admin->canEnrol() && $admin->hasActivationCode() && $admin->mfa_secret === null
                && hash_equals($admin->mfa_activation_hash, $digest), 422, 'This invitation is invalid or expired. Ask a Super Admin for a new one.');

            return $this->beginSetup($admin);
        });
    }

    private function challenge(AdminUser $admin, string $step, array $extra = []): JsonResponse
    {
        $nonce = bin2hex(random_bytes(32));
        $admin->challenge_hash = hash('sha256', $nonce);
        $admin->challenge_expires_at = now()->addMinutes(5);
        $admin->challenge_failures = 0;
        $admin->save();

        return response()->json([
            'challenge' => $nonce, 'step' => $step,
            'password_change_required' => $admin->needsPasswordChange(),
        ] + $extra, 202);
    }

    private function pending(#[\SensitiveParameter] string $nonce): AdminUser
    {
        $admin = AdminUser::where('challenge_hash', hash('sha256', $nonce))->lockForUpdate()->first();
        abort_unless($admin && ! $admin->disabled_at && $admin->challenge_expires_at?->isFuture(), 410, 'Sign in again.');

        abort_if(RateLimiter::tooManyAttempts('admin-factor:'.$admin->id, 5), 429, 'Wait before trying again.');

        return $admin;
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => self::CHALLENGE, 'activation_code' => ['required', 'string', 'max:64']]);

        return DB::transaction(function () use ($data) {
            $admin = $this->pending($data['challenge']);
            if (! $admin->canEnrol() || $admin->invitation_pending || $admin->mfa_secret !== null || ! $admin->hasActivationCode()
                || ! hash_equals((string) $admin->mfa_activation_hash, hash('sha256', $data['activation_code']))) {
                return $this->reject($admin, 'activation_code');
            }

            return $this->beginSetup($admin);
        });
    }

    private function beginSetup(AdminUser $admin): JsonResponse
    {
        $admin->mfa_activation_hash = null;
        $admin->mfa_activation_expires_at = null;
        $admin->mfa_secret = bin2hex(random_bytes(20));
        AdminAudit::record('admin.activation_used', $admin->id);

        return $this->challenge($admin, 'enrol', Authenticator::setup($admin->mfa_secret, $admin->email));
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => self::CHALLENGE, 'code' => ['required', 'string', 'max:64']]);

        return DB::transaction(function () use ($request, $data) {
            $admin = $this->pending($data['challenge']);
            abort_if($admin->mfa_secret === null, 410, 'Activate your authenticator first.');
            $change = $admin->needsPasswordChange();
            if ($change) {
                $request->validate(['new_password' => AdminPassword::rules()]);
            }
            $enrol = $admin->mfa_last_step === null;
            abort_if($enrol && ! $admin->canEnrol(), 403, 'Ask a Super Admin to approve access.');
            $step = Authenticator::match($admin->mfa_secret, $data['code'], $admin->mfa_last_step);
            if ($step !== null) {
                $admin->mfa_last_step = $step;
            } elseif (! $enrol && $this->useRecoveryCode($admin, $data['code'])) {
                AdminAudit::record('admin.recovery_code_used', $admin->id);
            } else {
                return $this->reject($admin, 'code');
            }

            $result = [];
            if ($enrol) {
                $admin->invitation_pending = false;
                $codes = array_map(fn () => implode('-', str_split(bin2hex(random_bytes(16)), 8)), range(1, 8));
                $admin->mfa_recovery_hashes = array_map(fn ($code) => hash('sha256', $code), $codes);
                $result['recovery_codes'] = $codes;
                AdminAudit::record('admin.enrolled', $admin->id);
            }
            if ($change) {
                AdminPassword::change($admin, $request->input('new_password'), 'new_password');
                Password::broker('admin_users')->deleteToken($admin);
            }
            $admin->clearChallenge();
            $admin->save();
            $admin->tokens()->delete();
            $expires = now()->addHours(8)->min($admin->password_changed_at->addDays(365));
            $token = $admin->createToken('admin-token', ['admin', 'mfa'], $expires);
            RateLimiter::clear('admin-factor:'.$admin->id);
            AdminAudit::record('admin.login', $admin->id);

            return response()->json(['user' => $admin->only(self::PROFILE)] + $result)
                ->cookie('admin_token', $token->plainTextToken, 480, '/', null, $request->isSecure(), true, false, 'lax');
        });
    }

    private function useRecoveryCode(AdminUser $admin, #[\SensitiveParameter] string $code): bool
    {
        $hashes = $admin->mfa_recovery_hashes ?? [];
        $hash = hash('sha256', $code);
        foreach ($hashes as $index => $candidate) {
            if (hash_equals($candidate, $hash)) {
                unset($hashes[$index]);
                $admin->mfa_recovery_hashes = array_values($hashes);

                return true;
            }
        }

        return false;
    }

    // Returning a response instead of throwing commits failed attempts and the audit record.
    private function reject(AdminUser $admin, string $field): JsonResponse
    {
        $failures = RateLimiter::hit('admin-factor:'.$admin->id, 300);
        $expired = ++$admin->challenge_failures >= 5 || $failures >= 5;
        if ($expired) {
            $admin->clearChallenge();
        }
        $admin->save();
        AdminAudit::record('admin.factor_failed', $admin->id);
        $message = $expired ? 'Sign in again.' : 'The code was not accepted.';

        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], $expired ? 410 : 422);
    }
}
