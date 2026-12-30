<?php

namespace Tests\Feature;

use App\Mail\AdminActivationLink;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

final class AdminEmailActivationTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = '/api/admin/login';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://qa.example.test']);
        Mail::fake();
    }

    private function pending(array $attributes = []): AdminUser
    {
        return AdminUser::factory()->create($attributes + [
            'mfa_last_step' => null, 'mfa_secret' => null, 'password_changed_at' => null,
        ]);
    }

    private function login(AdminUser $admin): array
    {
        return ['email' => $admin->email, 'password' => 'password'];
    }

    public function test_password_then_email_then_authenticator_keeps_secrets_out_of_http_and_audit(): void
    {
        $admin = $this->pending();
        $login = $this->postJson(self::LOGIN, $this->login($admin))->assertStatus(202)
            ->assertJsonPath('activation_allowed', true)->assertJsonPath('activation_sent', true)
            ->assertCookieMissing('admin_token');
        $mail = Mail::sent(AdminActivationLink::class)->sole();
        $this->assertTrue($mail->hasTo($admin->email));
        $this->assertSame('https://qa.example.test/admin/login#activation='.$mail->activationCode, $mail->activationUrl);
        $this->assertSame(hash('sha256', $mail->activationCode), $admin->refresh()->mfa_activation_hash);
        $this->assertStringNotContainsString($mail->activationCode, $login->getContent());
        $mail->assertSeeInHtml($mail->activationUrl);
        $mail->assertSeeInText($mail->activationCode);
        // Following the email link starts another password challenge without replacing the link.
        $fresh = $this->postJson(self::LOGIN, $this->login($admin))->assertStatus(202)->json('challenge');
        Mail::assertSentCount(1);
        $this->postJson(self::LOGIN.'/activate', [
            'challenge' => $login->json('challenge'), 'activation_code' => $mail->activationCode,
        ])->assertGone();
        $this->postJson(self::LOGIN.'/accept-invite', ['activation_code' => $mail->activationCode])->assertUnprocessable();
        $this->postJson(self::LOGIN.'/activate', ['challenge' => $fresh, 'activation_code' => $mail->activationCode])
            ->assertStatus(202)->assertJsonPath('step', 'enrol')->assertCookieMissing('admin_token');
        $this->assertNull($admin->refresh()->mfa_activation_hash);
        $this->assertStringNotContainsString($mail->activationCode, DB::table('audit_logs')->get()->toJson());
        $this->assertDatabaseEmpty('personal_access_tokens');
    }

    public function test_resend_requires_password_challenge_and_replaces_only_the_old_code(): void
    {
        $admin = $this->pending();
        $challenge = ['challenge' => $this->postJson(self::LOGIN, $this->login($admin))->json('challenge')];
        $first = Mail::sent(AdminActivationLink::class)->sole()->activationCode;
        $this->postJson(self::LOGIN.'/send-activation', $challenge)->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson(self::LOGIN.'/send-activation', $challenge)->assertOk();
        $second = Mail::sent(AdminActivationLink::class)->last()->activationCode;
        $this->assertNotSame($first, $second);
        $this->postJson(self::LOGIN.'/activate', $challenge + ['activation_code' => $first])->assertUnprocessable();
        $this->postJson(self::LOGIN.'/activate', $challenge + ['activation_code' => $second])->assertStatus(202);
        $this->postJson(self::LOGIN.'/send-activation', $challenge)->assertGone();
    }

    public function test_no_activation_without_assignment_or_for_enrolled_or_disabled_users(): void
    {
        $admin = $this->pending(['job_role' => null]);
        $challenge = $this->postJson(self::LOGIN, $this->login($admin))->assertStatus(202)
            ->assertJsonPath('activation_allowed', false)->json('challenge');
        $this->postJson(self::LOGIN.'/send-activation', compact('challenge'))->assertForbidden();
        $enrolled = AdminUser::factory()->create();
        $challenge = $this->postJson(self::LOGIN, $this->login($enrolled))->assertJsonPath('step', 'verify')->json('challenge');
        $this->postJson(self::LOGIN.'/send-activation', compact('challenge'))->assertForbidden();
        $disabled = $this->pending(['disabled_at' => now()]);
        $this->postJson(self::LOGIN, $this->login($disabled))->assertUnprocessable();
        Mail::assertNothingSent();
    }

    public function test_one_use_invitation_requires_both_first_password_and_mfa(): void
    {
        $this->travelTo(Carbon::createFromTimestampUTC(2000000000));
        $admin = $this->pending(['invitation_pending' => true, 'job_role' => 'admin']);
        $this->artisan("admin:access email $admin->id")
            ->expectsConfirmation('Have you verified this person and authorised email for this account?', 'yes')
            ->assertSuccessful();
        $this->postJson(self::LOGIN, $this->login($admin))->assertUnprocessable();
        $mail = Mail::sent(AdminActivationLink::class)->sole();
        $this->assertSame('https://qa.example.test/admin/login#invite='.$mail->activationCode, $mail->activationUrl);
        $mail->assertSeeInHtml($mail->activationUrl);
        $data = ['activation_code' => $mail->activationCode];
        $enrol = $this->postJson(self::LOGIN.'/accept-invite', $data)->assertStatus(202)
            ->assertJsonPath('password_change_required', true)->assertJsonPath('step', 'enrol')
            ->assertJsonStructure(['challenge', 'qr_code', 'setup_key'])->assertCookieMissing('admin_token');
        $this->postJson(self::LOGIN.'/accept-invite', $data)->assertUnprocessable();
        $this->assertTrue($admin->refresh()->invitation_pending);
        $admin->forceFill(['mfa_secret' => bin2hex('12345678901234567890')])->save();
        $verify = ['challenge' => $enrol->json('challenge'), 'code' => '279037'];
        $this->postJson(self::LOGIN.'/verify', $verify)->assertJsonValidationErrors('new_password');
        $password = 'A-New-Long-Password!';
        $this->postJson(self::LOGIN.'/verify', $verify + [
            'new_password' => $password, 'new_password_confirmation' => $password,
        ])->assertOk()->assertCookie('admin_token')->assertJsonPath('user.job_role', 'admin')->assertJsonCount(8, 'recovery_codes');
        $this->assertFalse($admin->refresh()->invitation_pending);
        $this->assertTrue(Hash::check($password, $admin->password));
    }

    public function test_expired_invitations_and_password_resets_cannot_bypass_staff_approval(): void
    {
        $code = bin2hex(random_bytes(16));
        $invited = $this->pending(['invitation_pending' => true, 'mfa_activation_hash' => hash('sha256', $code),
            'mfa_activation_expires_at' => now()->subSecond()]);
        $this->postJson(self::LOGIN.'/accept-invite', ['activation_code' => $code])->assertUnprocessable();
        foreach ([$invited, $this->pending(['disabled_at' => now()])] as $admin) {
            $this->travel(61)->seconds();
            $this->postJson('/api/admin/forgot-password', ['email' => $admin->email])->assertOk();
            $token = Password::broker('admin_users')->createToken($admin);
            $this->postJson('/api/admin/reset-password', [
                'email' => $admin->email, 'token' => $token, 'password' => 'Example!Password12', 'password_confirmation' => 'Example!Password12',
            ])->assertUnprocessable();
        }
        Mail::assertNothingSent();
    }

    public function test_insecure_mail_transport_does_not_create_a_code_or_challenge(): void
    {
        $admin = $this->pending();
        $this->app['env'] = 'qa';
        config(['mail.default' => 'failover']);
        $this->postJson('https://localhost'.self::LOGIN, $this->login($admin))->assertStatus(503);
        $this->assertNull($admin->refresh()->mfa_activation_hash);
        $this->assertNull($admin->challenge_hash);
        Mail::assertNothingSent();
    }
}
