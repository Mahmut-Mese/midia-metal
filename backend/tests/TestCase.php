<?php

namespace Tests;

use App\Models\AdminUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\PersonalAccessToken;

abstract class TestCase extends BaseTestCase
{
    /** Acting as a staff fixture simulates an MFA session. Authentication tests use real HTTP login. */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        if ($user instanceof AdminUser && $guard === 'sanctum') {
            url()->forceScheme('https');
            if (! $user->currentAccessToken()) {
                $user->withAccessToken(new PersonalAccessToken(['abilities' => ['admin', 'mfa']]));
            }
        }

        return parent::actingAs($user, $guard);
    }
}
