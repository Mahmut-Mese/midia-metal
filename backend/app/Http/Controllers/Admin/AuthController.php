<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AdminPasswordReset;
use App\Models\AdminUser;
use App\Security\AdminActivation;
use App\Security\AdminAudit;
use App\Security\AdminPassword;
use App\Security\AdminSignIn;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function login(Request $request, AdminSignIn $signIn): JsonResponse
    {
        return $signIn->start($request);
    }

    public function activate(Request $request, AdminSignIn $signIn): JsonResponse
    {
        return $signIn->activate($request);
    }

    public function sendActivation(Request $request, AdminSignIn $signIn): JsonResponse
    {
        return $signIn->sendActivation($request);
    }

    public function acceptInvite(Request $request, AdminSignIn $signIn): JsonResponse
    {
        return $signIn->acceptInvite($request);
    }

    public function verify(Request $request, AdminSignIn $signIn): JsonResponse
    {
        return $signIn->verify($request);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        AdminAudit::record('admin.logout', $request->user()->id);

        return response()->json(['message' => 'Logged out successfully'])
            ->withoutCookie('admin_token', '/');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->user()->only(AdminSignIn::PROFILE));
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email|max:255']);
        AdminActivation::requirePrivateMailer();
        Password::broker('admin_users')->sendResetLink(
            $request->only('email') + ['disabled_at' => null, 'invitation_pending' => false],
            function ($user, $token) {
                Mail::to($user->email)->send(new AdminPasswordReset($user, $token));
                AdminAudit::record('admin.reset_requested', $user->id);
            }
        );

        return response()->json(['message' => 'If the account is eligible, a reset link will be sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email|max:255',
            'password' => AdminPassword::rules(),
        ]);
        $status = DB::transaction(function () use ($request) {
            // Serialise use of the reset link with login, recovery and other password changes.
            AdminUser::where('email', $request->email)->lockForUpdate()->first();

            return Password::broker('admin_users')->reset(
                $request->only('email', 'password', 'password_confirmation', 'token') + ['disabled_at' => null, 'invitation_pending' => false],
                function (AdminUser $user, $password) {
                    AdminPassword::change($user, $password, 'password');
                    $user->setRememberToken(Str::random(60));
                    $user->save();
                    event(new PasswordReset($user));
                }
            );
        });

        return $status === Password::PASSWORD_RESET
            ? response()->json(['message' => __($status)])
            : response()->json(['message' => 'Invalid or expired reset link.'], 422);
    }
}
