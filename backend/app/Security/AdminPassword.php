<?php

namespace App\Security;

use App\Models\AdminUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AdminPassword
{
    public static function rules(): array
    {
        return ['bail', 'required', 'string', 'confirmed', 'min:12', 'regex:/[\p{P}\p{S}]/u',
            static function ($attribute, $value, $fail) {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Choose a password of at most 72 bytes without null characters.');
                }
            }];
    }

    public static function change(AdminUser $admin, #[\SensitiveParameter] string $password, string $field): void
    {
        if (Hash::check($password, $admin->password)) {
            throw ValidationException::withMessages([$field => ['Choose a different password.']]);
        }
        $admin->password = Hash::make($password);
        $admin->password_changed_at = now();
        $admin->mfa_activation_hash = null;
        $admin->mfa_activation_expires_at = null;
        $admin->clearChallenge();
        $admin->tokens()->delete();
        AdminAudit::record('admin.password_changed', $admin->id);
    }
}
