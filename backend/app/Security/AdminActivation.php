<?php

namespace App\Security;

use App\Mail\AdminActivationLink;
use App\Models\AdminUser;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class AdminActivation
{
    public static function requirePrivateMailer(): void
    {
        $transport = config('mail.mailers.'.config('mail.default').'.transport');
        if (! app()->environment('testing') && ! in_array($transport,
            ['smtp', 'sendmail', 'mailgun', 'ses', 'ses-v2', 'postmark', 'resend'], true)) {
            abort(503, 'A secure mail transport is required.');
        }
    }

    /** Call with the account locked in a transaction so failed delivery preserves any prior code. */
    public static function send(AdminUser $admin): void
    {
        abort_unless($admin->canEnrol() && $admin->mfa_secret === null, 403, 'This account cannot be activated.');
        if ($admin->hasActivationCode() && $admin->mfa_activation_expires_at->gt(now()->addMinutes(14))) {
            abort(429, 'Wait one minute before requesting another email.');
        }
        self::requirePrivateMailer();

        $code = bin2hex(random_bytes(16));
        $admin->mfa_activation_hash = hash('sha256', $code);
        $admin->mfa_activation_expires_at = now()->addMinutes(15);
        $admin->save();
        AdminAudit::record('admin.activation_requested', $admin->id);
        try {
            Mail::to($admin->email)->send(new AdminActivationLink($code, (bool) $admin->invitation_pending));
        } catch (Throwable) {
            // Transport exceptions can contain the recipient and the complete message.
            abort(503, 'The activation email could not be sent. Please try again later.');
        }
    }
}
