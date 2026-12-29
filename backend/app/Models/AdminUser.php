<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class AdminUser extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const JOBS = ['manager', 'catalogue', 'fulfilment', 'content'];

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_last_step',
        'mfa_recovery_hashes', 'mfa_activation_hash', 'mfa_activation_expires_at',
        'challenge_hash', 'challenge_expires_at', 'challenge_failures', 'invitation_pending', 'disabled_at'];

    protected $casts = [
        'password' => 'hashed',
        'password_changed_at' => 'immutable_datetime',
        'mfa_secret' => 'encrypted',
        'mfa_last_step' => 'integer',
        'mfa_recovery_hashes' => 'array',
        'mfa_activation_expires_at' => 'immutable_datetime',
        'challenge_expires_at' => 'immutable_datetime',
        'invitation_pending' => 'boolean',
        'disabled_at' => 'immutable_datetime',
    ];

    public function needsPasswordChange(): bool
    {
        return $this->invitation_pending || ! $this->password_changed_at || $this->password_changed_at->addDays(365)->lte(now());
    }

    public function canEnrol(): bool
    {
        return ! $this->disabled_at && $this->mfa_last_step === null && in_array($this->job_role, self::JOBS, true);
    }

    public function hasActivationCode(): bool
    {
        return $this->mfa_activation_hash !== null && $this->mfa_activation_expires_at?->isFuture();
    }

    public function clearChallenge(): void
    {
        $this->challenge_hash = null;
        $this->challenge_expires_at = null;
        $this->challenge_failures = 0;
        // An unconfirmed authenticator must never become a login factor.
        if ($this->mfa_last_step === null) {
            $this->mfa_secret = null;
        }
    }
}
