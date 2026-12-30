<?php

namespace Tests\Feature;

use App\Mail\AdminPasswordReset;
use App\Models\AdminUser;
use App\Models\Customer;
use App\Security\Authenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

final class AdminSignInTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = '/api/admin/login';

    private const VERIFY = self::LOGIN.'/verify';

    private const ACTIVATE = self::LOGIN.'/activate';

    private const NEW_PASSWORD = 'Demo-Only-Longer!Password';

    private const RFC_SECRET = '12345678901234567890';

    private function begin(AdminUser $admin, string $password = 'password'): string
    {
        $response = $this->postJson(self::LOGIN, ['email' => $admin->email, 'password' => $password])
            ->assertStatus(202)->assertCookieMissing('admin_token')->assertJsonMissingPath('user')
            ->assertJsonMissingPath('setup_key')->assertJsonMissingPath('qr_code')
            ->assertJsonPath('step', $admin->mfa_last_step === null ? 'activation' : 'verify');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        return $response->json('challenge');
    }

    private function newAdmin(): AdminUser
    {
        return AdminUser::factory()->create(['password_changed_at' => null, 'mfa_last_step' => null,
            'mfa_secret' => null, 'mfa_activation_hash' => hash('sha256', 'one-time-activation'),
            'mfa_activation_expires_at' => now()->addMinutes(15)]);
    }

    private function verifyFields(string $challenge, string $code, string $password = self::NEW_PASSWORD): array
    {
        return compact('challenge', 'code') + ['new_password' => $password, 'new_password_confirmation' => $password];
    }

    public function test_standard_authenticator_vectors_and_monotonic_replay_protection(): void
    {
        // Published RFC 6238 Appendix B SHA-1 cases, reduced to six digits.
        $secret = bin2hex(self::RFC_SECRET);
        $setup = Authenticator::setup($secret, 'test@example.test');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $setup['setup_key']);
        $this->assertStringStartsWith('data:image/png;base64,', $setup['qr_code']);
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924',
            2000000000 => '279037', 20000000000 => '353130'] as $timestamp => $code) {
            $this->travelTo(Carbon::createFromTimestampUTC($timestamp));
            $step = intdiv($timestamp, 30);
            $this->assertSame($step, Authenticator::match($secret, $code, null));
            $this->assertNull(Authenticator::match($secret, $code, $step));
        }
    }

    public function test_initial_activation_enrolment_password_upgrade_and_one_use_recovery(): void
    {
        $admin = $this->newAdmin();
        $old = $admin->createToken('old', ['admin']);
        $initial = $this->begin($admin);
        $this->postJson(self::ACTIVATE, ['challenge' => $initial, 'activation_code' => 'wrong'])
            ->assertUnprocessable()->assertJsonMissingPath('qr_code');
        $setup = $this->postJson(self::ACTIVATE, ['challenge' => $initial, 'activation_code' => 'one-time-activation'])
            ->assertStatus(202)->assertJsonPath('step', 'enrol')->assertJsonPath('password_change_required', true)
            ->assertCookieMissing('admin_token')->assertJsonStructure(['qr_code', 'setup_key']);
        $challenge = $setup->json('challenge');
        $this->assertNotSame($initial, $challenge);
        $this->postJson(self::ACTIVATE, ['challenge' => $initial, 'activation_code' => 'one-time-activation'])->assertGone();
        $admin->refresh();
        $this->assertNull($admin->mfa_activation_hash);
        $this->assertNull($admin->mfa_last_step);
        $this->assertNotSame($admin->mfa_secret, $admin->getRawOriginal('mfa_secret'));
        $this->assertNotSame($challenge, $admin->getRawOriginal('challenge_hash'));
        $this->assertArrayNotHasKey('mfa_secret', $admin->toArray());

        // Use a known standard test vector for verification of this freshly authorised session.
        $this->travelTo(Carbon::createFromTimestampUTC(2000000000));
        $admin->forceFill(['mfa_secret' => bin2hex(self::RFC_SECRET), 'challenge_expires_at' => now()->addMinute()])->save();
        $this->postJson(self::VERIFY, ['challenge' => $challenge, 'code' => '279037'])
            ->assertUnprocessable()->assertJsonValidationErrors('new_password');
        $this->postJson(self::VERIFY, $this->verifyFields($challenge, '279037', 'Short!'))
            ->assertUnprocessable()->assertJsonValidationErrors('new_password');
        $response = $this->postJson(self::VERIFY, $this->verifyFields($challenge, '279037'))
            ->assertOk()->assertCookie('admin_token')->assertJsonPath('user.job_role', 'super_admin')
            ->assertJsonCount(8, 'recovery_codes')->assertJsonMissingPath('user.mfa_secret');
        $first = $response->json('recovery_codes.0');
        $admin->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $admin->password));
        $this->assertFalse($admin->needsPasswordChange());
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $old->accessToken->id]);
        $this->assertStringNotContainsString($first, $admin->getRawOriginal('mfa_recovery_hashes'));
        $this->assertTrue($response->getCookie('admin_token', false)->isHttpOnly());
        $this->postJson(self::VERIFY, $this->verifyFields($challenge, '279037'))->assertGone();
        $again = $this->begin($admin, self::NEW_PASSWORD);
        $this->postJson(self::VERIFY, ['challenge' => $again, 'code' => '279037'])->assertUnprocessable();
        $this->travel(1)->minute();
        $this->postJson(self::VERIFY, ['challenge' => $again, 'code' => $first])->assertOk()->assertJsonMissingPath('recovery_codes');
        $this->travel(1)->minute();
        $third = $this->begin($admin, self::NEW_PASSWORD);
        $this->postJson(self::VERIFY, ['challenge' => $third, 'code' => $first])->assertUnprocessable();
        $this->assertCount(7, $admin->fresh()->mfa_recovery_hashes);
        $audit = json_encode(DB::table('audit_logs')->get());
        foreach ([$admin->email, self::NEW_PASSWORD, $first, 'one-time-activation', $setup->json('setup_key'), $admin->mfa_secret, $challenge] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $audit);
        }
    }

    public function test_challenges_expire_and_stop_after_five_bad_codes(): void
    {
        $admin = $this->newAdmin();
        $challenge = $this->begin($admin);
        $this->travel(5)->minutes();
        $this->postJson(self::ACTIVATE, ['challenge' => $challenge, 'activation_code' => 'one-time-activation'])->assertGone();
        $this->travel(11)->minutes();
        $challenge = $this->begin($admin);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson(self::ACTIVATE, ['challenge' => $challenge, 'activation_code' => 'one-time-activation'])
                ->assertStatus($attempt === 5 ? 410 : 422)->assertCookieMissing('admin_token');
        }
        $this->assertNull($admin->fresh()->challenge_hash);
        $this->assertDatabaseEmpty('personal_access_tokens');
    }

    public function test_account_limit_survives_challenge_replacement_and_new_networks(): void
    {
        $admin = $this->newAdmin();
        foreach ([1, 2, 3, 4, 5] as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt]);
            $this->postJson(self::ACTIVATE, ['challenge' => $this->begin($admin), 'activation_code' => 'wrong'])
                ->assertStatus($attempt === 5 ? 410 : 422);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6']);
        $this->postJson(self::ACTIVATE, ['challenge' => $this->begin($admin), 'activation_code' => 'one-time-activation'])
            ->assertStatus(429)->assertJsonMissingPath('setup_key');
    }

    public function test_password_reset_is_separate_from_customer_and_cannot_remove_mfa(): void
    {
        $admin = AdminUser::factory()->create(['password' => self::NEW_PASSWORD]);
        $secret = $admin->mfa_secret;
        $customer = Customer::factory()->create(['email' => $admin->email]);
        $customerToken = Password::broker('customers')->createToken($customer);
        $challenge = $this->begin($admin, self::NEW_PASSWORD);
        $reset = fn ($token, $password) => $this->postJson('/api/admin/reset-password', [
            'token' => $token, 'email' => $admin->email, 'password' => $password, 'password_confirmation' => $password,
        ]);
        $reset($customerToken, 'Other!Password123')->assertUnprocessable();
        $token = Password::broker('admin_users')->createToken($admin);
        $this->travel(1)->minute();
        $reset($token, self::NEW_PASSWORD)->assertUnprocessable()->assertJsonValidationErrors('password');
        $reset($token, 'OnlyAlphanumeric123')->assertUnprocessable()->assertJsonValidationErrors('password');
        $reset($token, str_repeat('é', 36).'!')->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->travel(1)->minute();
        $reset($token, 'Other!Password123')->assertOk();
        $this->assertSame($secret, $admin->fresh()->mfa_secret);
        $this->assertTrue(Password::broker('customers')->tokenExists($customer, $customerToken));
        $this->postJson(self::VERIFY, ['challenge' => $challenge, 'code' => '123456'])->assertGone();
        $this->begin($admin->fresh(), 'Other!Password123');
    }

    public function test_secure_admin_transport_legacy_token_rejection_and_yearly_expiry(): void
    {
        $this->app['env'] = 'production';
        $this->getJson('http://localhost/api/admin/me')->assertForbidden();
        $this->postJson('http://localhost/api/admin/login', [])->assertForbidden();
        $this->travelTo(Carbon::createFromTimestampUTC(2000000000));
        $admin = AdminUser::factory()->create(['password_changed_at' => now()->subDays(365)->addMinute(),
            'mfa_secret' => bin2hex(self::RFC_SECRET)]);
        $legacy = $admin->createToken('legacy', ['admin']);
        $this->withToken($legacy->plainTextToken)->getJson('https://localhost/api/admin/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        url()->forceScheme('https');
        $challenge = $this->begin($admin);
        $response = $this->postJson(self::VERIFY, ['challenge' => $challenge, 'code' => '279037'])->assertOk();
        $cookie = $response->getCookie('admin_token', false);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($admin->tokens()->sole()->expires_at->eq(now()->addMinute()));
        $this->withToken($cookie->getValue())->getJson('/api/admin/me')->assertOk()->assertJsonPath('job_role', 'super_admin');
        $this->app['auth']->forgetGuards();
        $this->travel(1)->minute();
        $this->getJson('/api/admin/me')->assertUnauthorized();
        $this->postJson(self::LOGIN, ['email' => $admin->email, 'password' => 'password'])
            ->assertStatus(202)->assertJsonPath('password_change_required', true);
    }

    public function test_admin_reset_email_uses_configured_origin_and_fragment_only(): void
    {
        Mail::fake();
        config(['app.frontend_url' => 'https://shop.example.test']);
        $admin = AdminUser::factory()->create();
        $this->postJson('/api/admin/forgot-password', ['email' => $admin->email])->assertOk();
        Mail::assertSent(AdminPasswordReset::class, fn ($m) => str_starts_with($m->resetUrl, 'https://shop.example.test/admin/reset-password#token=')
            && ! parse_url($m->resetUrl, PHP_URL_QUERY));
    }

    public function test_reset_never_falls_back_to_log_delivery(): void
    {
        $this->app['env'] = 'qa';
        Mail::fake();
        $admin = AdminUser::factory()->create();
        foreach (['log', 'failover'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->postJson('https://localhost/api/admin/forgot-password', ['email' => $admin->email])->assertStatus(503);
        }
        Mail::assertNothingSent();
        $this->assertDatabaseEmpty('admin_password_reset_tokens');
    }

    public function test_preflight_flags_incomplete_access_without_disclosing_secrets(): void
    {
        AdminUser::factory()->create(['job_role' => 'admin']);
        $admin = $this->newAdmin();
        $this->artisan('admin:security-check')
            ->expectsOutputToContain('REVIEW  Enrolled Super Admin available')
            ->doesntExpectOutputToContain($admin->email)
            ->doesntExpectOutputToContain($admin->mfa_activation_hash)
            ->assertFailed();
        $admin->forceFill(['mfa_secret' => bin2hex(random_bytes(20)), 'mfa_last_step' => 123, 'password_changed_at' => now()])->save();
        $this->artisan('admin:security-check')
            ->expectsOutputToContain('PASS    Enrolled Super Admin available')
            ->expectsOutputToContain('PASS    Assigned accounts have readable encrypted authenticator keys')
            ->doesntExpectOutputToContain($admin->mfa_secret)
            ->assertFailed(); // The isolated test environment cannot pass as hosted.
    }

    public function test_console_does_not_assign_legacy_or_unknown_roles(): void
    {
        $admin = AdminUser::factory()->create(['job_role' => 'admin']);
        foreach (['manager', 'catalogue', 'fulfilment', 'content', 'owner'] as $role) {
            $this->artisan("admin:access assign $admin->id $role")->assertExitCode(2);
        }
        $this->assertSame('admin', $admin->refresh()->job_role);
    }

    public function test_console_role_changes_and_loss_recovery_revoke_sessions_and_old_codes(): void
    {
        AdminUser::factory()->create();
        $admin = AdminUser::factory()->create(['mfa_recovery_hashes' => ['example']]);
        $admin->createToken('admin', ['admin', 'mfa']);
        $this->begin($admin);
        $this->artisan("admin:access assign $admin->id admin")
            ->expectsConfirmation('Have you verified this person and authorised assign admin for this account?', 'yes')->assertSuccessful();
        $this->assertSame('admin', $admin->refresh()->job_role);
        $this->assertNull($admin->challenge_hash);
        $this->assertDatabaseEmpty('personal_access_tokens');
        $this->assertNotNull($admin->mfa_secret);
        $this->artisan("admin:access recover $admin->id")
            ->expectsConfirmation('Have you verified this person and authorised recover for this account?', 'yes')->assertSuccessful();
        $this->assertNull($admin->refresh()->mfa_secret);
        $this->assertNull($admin->mfa_recovery_hashes);
        $this->assertTrue($admin->needsPasswordChange());
        $this->assertTrue($admin->mfa_activation_expires_at->isFuture());
        $this->artisan("admin:access disable $admin->id")
            ->expectsConfirmation('Have you verified this person and authorised disable for this account?', 'yes')->assertSuccessful();
        $this->assertNull($admin->refresh()->job_role);
        $this->assertNull($admin->mfa_activation_hash);
    }
}
