<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Security\AdminActivation;
use App\Security\AdminAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StaffAccessController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $staff = AdminUser::orderBy('id')->get([
            'id', 'name', 'email', 'job_role', 'disabled_at', 'invitation_pending',
            'mfa_last_step', 'password_changed_at', 'mfa_activation_hash', 'mfa_activation_expires_at',
        ]);

        return response()->json([
            'current_id' => $request->user()->id,
            'staff' => $staff->map(function (AdminUser $user) {
                $role = $user->job_role;

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'job_role' => $role,
                    'status' => match (true) {
                        $user->disabled_at !== null => 'disabled',
                        $role === null => 'unassigned',
                        $user->invitation_pending => 'invited',
                        $user->mfa_last_step === null => 'pending',
                        default => 'active',
                    },
                    'password_change_required' => $user->needsPasswordChange(),
                    'activation_pending' => $user->hasActivationCode(),
                ];
            }),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->confirmSuperAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'job_role' => ['required', 'string', Rule::in(AdminUser::JOBS)],
        ]);

        return DB::transaction(function () use ($request, $data) {
            $this->lockAccounts($request);
            $email = Str::lower($data['email']);
            $duplicate = ['email' => ['This email already belongs to a staff account.']];
            if (AdminUser::whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages($duplicate);
            }
            $user = new AdminUser([
                'name' => $data['name'], 'email' => $email, 'role' => 'admin',
                'password' => bin2hex(random_bytes(32)).'!',
            ]);
            $user->job_role = $data['job_role'];
            $user->invitation_pending = true;
            try {
                $user->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages($duplicate);
            }

            AdminAudit::record('admin.staff_invited', $request->user()->id, [
                'target_admin_id' => $user->id, 'job_role' => $user->job_role,
            ]);
            AdminActivation::send($user);

            return response()->json(['message' => 'Invitation sent.'], 201);
        });
    }

    public function update(Request $request, int $id, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['assign', 'activate', 'recover', 'disable'], true), 404);
        abort_if($id === $request->user()->id, 422, 'Another Super Admin must change your account.');
        $this->confirmSuperAdmin($request);
        $role = $action === 'assign' ? $request->validate([
            'job_role' => ['required', 'string', Rule::in(AdminUser::JOBS)],
        ])['job_role'] : null;

        return DB::transaction(function () use ($request, $id, $action, $role) {
            $user = $this->lockAccounts($request, $id);
            abort_if($action !== 'assign' && $user->disabled_at, 422, 'Assign a role before reactivating this account.');
            if (in_array($action, ['activate', 'recover'], true)) {
                abort_unless(in_array($user->job_role, AdminUser::JOBS, true), 422, 'Assign a role first.');
                abort_if($action === 'activate' && $user->mfa_last_step !== null, 422, 'Already enrolled. Use recovery for a lost device.');
                abort_if($action === 'recover' && $user->mfa_last_step === null, 422, 'This account has no enrolled authenticator.');
            }

            $user->tokens()->delete();
            Password::broker('admin_users')->deleteToken($user);
            $user->clearChallenge();
            // A resend must respect the same cooldown as the sign-in form.
            if ($action !== 'activate') {
                $user->mfa_activation_hash = null;
                $user->mfa_activation_expires_at = null;
            }
            if ($action === 'assign') {
                if ($user->disabled_at) {
                    $user->disabled_at = null;
                    $user->invitation_pending = true;
                }
                $user->job_role = $role;
            }
            if (in_array($action, ['recover', 'disable'], true)) {
                $user->mfa_secret = null;
                $user->mfa_last_step = null;
                $user->mfa_recovery_hashes = null;
                $user->password_changed_at = null;
                $user->setRememberToken(null);
            }
            if ($action === 'disable') {
                $user->job_role = null;
                $user->disabled_at = now();
                $user->invitation_pending = false;
                $user->password = bin2hex(random_bytes(32)).'!';
            }
            $user->save();
            AdminAudit::record('admin.staff_'.$action, $request->user()->id, [
                'target_admin_id' => $id, 'job_role' => $user->job_role,
            ]);
            if (in_array($action, ['activate', 'recover'], true)) {
                AdminActivation::send($user);
            }

            return response()->json(['message' => match ($action) {
                'assign' => 'Role assigned. Previous sessions have been revoked.',
                'activate' => $user->invitation_pending ? 'Invitation sent.' : 'Activation email sent.',
                'recover' => 'Previous authenticator and sessions revoked. A new activation email was sent.',
                'disable' => 'Access disabled and all sessions revoked.',
            }]);
        });
    }

    private function confirmSuperAdmin(Request $request): void
    {
        $superAdmin = $request->user();
        $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'identity_verified' => ['required', 'accepted'],
        ]);
        $key = 'staff-confirm:'.$superAdmin->id;
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Wait before trying again.');
        if (! Hash::check($request->input('current_password'), $superAdmin->password)) {
            RateLimiter::hit($key, 300);
            AdminAudit::record('admin.staff_confirmation_failed', $superAdmin->id);
            throw ValidationException::withMessages(['current_password' => ['Your current password is incorrect.']]);
        }
        RateLimiter::clear($key);
    }

    /** Lock both accounts in ID order so concurrent Super Admins cannot demote or disable each other. */
    private function lockAccounts(Request $request, ?int $target = null): ?AdminUser
    {
        $actor = $request->user();
        $accounts = AdminUser::whereKey(array_filter([$actor->id, $target]))->orderBy('id')->lockForUpdate()->get();
        $superAdmin = $accounts->find($actor->id);
        abort_unless($superAdmin && $superAdmin->job_role === AdminUser::SUPER_ADMIN && ! $superAdmin->disabled_at
            && $superAdmin->mfa_last_step !== null && ! $superAdmin->needsPasswordChange()
            && hash_equals($superAdmin->password, $actor->password), 403, 'Super Admin access has changed. Sign in again.');
        $tokenId = $actor->currentAccessToken()->getKey();
        if ($tokenId !== null) {
            abort_unless($superAdmin->tokens()->whereKey($tokenId)->lockForUpdate()->first(), 401, 'Sign in again.');
        }

        return $target === null ? null : $accounts->findOrFail($target);
    }
}
