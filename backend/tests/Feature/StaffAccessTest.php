<?php

namespace Tests\Feature;

use App\Mail\AdminActivationLink;
use App\Models\AdminUser;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

final class StaffAccessTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = '/api/admin/staff';

    private const CONFIRM = ['current_password' => 'password', 'identity_verified' => true];

    private const INVITE = ['name' => 'New Editor', 'email' => 'editor@example.test', 'job_role' => 'admin'];

    private AdminUser $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.frontend_url' => 'https://shop.example.test']);
        $this->superAdmin = AdminUser::factory()->create();
        $this->actingAs($this->superAdmin, 'sanctum');
    }

    public function test_staff_management_requires_super_admin_access_even_with_the_legacy_flag(): void
    {
        foreach (['admin', null] as $role) {
            $this->actingAs(AdminUser::factory()->legacySuperAdmin()->create(['job_role' => $role]), 'sanctum');
            $this->getJson(self::STAFF)->assertForbidden()->assertDontSee($this->superAdmin->email);
            $this->postJson(self::STAFF, self::CONFIRM + self::INVITE)->assertForbidden();
            $this->postJson(self::STAFF.'/'.$this->superAdmin->id.'/assign', ['job_role' => 'admin'] + self::CONFIRM)->assertForbidden();
            $this->postJson(self::STAFF.'/'.$this->superAdmin->id.'/disable', self::CONFIRM)->assertForbidden();
        }
        Mail::assertNothingSent();
        $this->assertSame('super_admin', $this->superAdmin->refresh()->job_role);
    }

    public function test_existing_manager_keeps_access_and_can_invite_another_super_admin(): void
    {
        DB::table('admin_users')->where('id', $this->superAdmin->id)->update(['job_role' => 'manager']);
        $this->superAdmin->refresh();
        $this->getJson('/api/admin/me')->assertOk()->assertJsonPath('job_role', 'super_admin');
        $this->getJson(self::STAFF)->assertOk()->assertJsonPath('staff.0.job_role', 'super_admin');
        $this->postJson(self::STAFF, ['job_role' => 'super_admin'] + self::CONFIRM + self::INVITE)->assertCreated();
        $this->assertDatabaseHas('admin_users', ['email' => self::INVITE['email'], 'job_role' => 'super_admin']);
        $this->assertDatabaseHas('admin_users', ['id' => $this->superAdmin->id, 'job_role' => 'manager']);
        Mail::assertSentCount(1);
    }

    public function test_invites_and_role_changes_reject_retired_or_unknown_roles(): void
    {
        $target = AdminUser::factory()->create(['job_role' => 'admin']);
        foreach (['manager', 'catalogue', 'fulfilment', 'content', 'owner'] as $role) {
            $payload = ['job_role' => $role] + self::CONFIRM;
            $this->postJson(self::STAFF, $payload + self::INVITE)->assertUnprocessable()->assertJsonValidationErrors('job_role');
            $this->postJson(self::STAFF."/$target->id/assign", $payload)->assertUnprocessable()->assertJsonValidationErrors('job_role');
        }
        $this->assertSame('admin', $target->refresh()->job_role);
        $this->assertDatabaseCount('admin_users', 2);
        Mail::assertNothingSent();
    }

    public function test_invitation_has_no_known_password_and_does_not_expose_tokens_or_accept_a_supplied_password(): void
    {
        $this->postJson(self::STAFF, self::CONFIRM + self::INVITE + ['password' => 'AttackerChosen!Password', 'role' => 'super_admin'])
            ->assertCreated()->assertJsonStructure(['message'])->assertJsonMissingPath('activation_code');
        $staff = AdminUser::whereEmail(self::INVITE['email'])->sole();
        $this->assertFalse(Hash::check('AttackerChosen!Password', $staff->password));
        $this->assertSame('admin', $staff->role);
        $this->assertTrue($staff->invitation_pending);
        $this->assertNull($staff->password_changed_at);
        $this->assertNull($staff->mfa_last_step);
        Mail::assertSent(AdminActivationLink::class, fn ($mail) => $mail->hasTo($staff->email)
            && str_starts_with($mail->activationUrl, 'https://shop.example.test/admin/login#invite='));
        $this->getJson(self::STAFF)->assertOk()->assertJsonPath('current_id', $this->superAdmin->id)
            ->assertJsonPath('staff.0.status', 'active')->assertJsonPath('staff.1.status', 'invited')
            ->assertJsonPath('staff.1.job_role', 'admin')->assertJsonPath('staff.1.activation_pending', true)
            ->assertJsonPath('staff.1.password_change_required', true)
            ->assertJsonMissingPath('staff.1.mfa_activation_hash')->assertJsonMissingPath('staff.0.mfa_secret')
            ->assertJsonMissingPath('staff.1.password')->assertDontSee($staff->mfa_activation_hash);
        $audit = AuditLog::where('action', 'admin.staff_invited')->sole();
        $this->assertSame($this->superAdmin->id, $audit->admin_user_id);
        $this->assertSame($staff->id, $audit->changes['target_admin_id']);
        $this->assertStringNotContainsString($staff->email, $audit->toJson());
        $this->assertStringNotContainsString($staff->mfa_activation_hash, $audit->toJson());

        $this->postJson(self::STAFF, ['email' => 'EDITOR@EXAMPLE.TEST'] + self::CONFIRM + self::INVITE)
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('admin_users', 2);
        Mail::assertSentCount(1);
    }

    public function test_promotion_requires_super_admin_password_and_identity_approval(): void
    {
        $target = AdminUser::factory()->create(['job_role' => 'admin']);
        $url = self::STAFF."/$target->id/assign";
        $this->postJson($url, ['current_password' => 'password', 'job_role' => 'super_admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('identity_verified');
        $this->postJson($url, ['current_password' => 'wrong', 'identity_verified' => true, 'job_role' => 'super_admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson(self::STAFF, self::INVITE)->assertUnprocessable();
        $this->assertSame('admin', $target->fresh()->job_role);
        $this->postJson($url, ['job_role' => 'super_admin'] + self::CONFIRM)->assertOk();
        $this->assertSame('super_admin', $target->refresh()->getRawOriginal('job_role'));
        Mail::assertNothingSent();
    }

    public function test_current_super_admin_cannot_revoke_their_own_access_or_factor(): void
    {
        foreach (['disable', 'recover', 'assign', 'activate'] as $action) {
            $this->postJson(self::STAFF.'/'.$this->superAdmin->id.'/'.$action, ['job_role' => 'admin'] + self::CONFIRM)
                ->assertUnprocessable();
        }
        $this->assertSame('super_admin', $this->superAdmin->fresh()->job_role);
        $this->assertNotNull($this->superAdmin->fresh()->mfa_secret);
        Mail::assertNothingSent();
    }

    public function test_password_confirmation_failures_are_limited_across_actions(): void
    {
        $target = AdminUser::factory()->create();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::STAFF."/$target->id/disable", ['current_password' => 'wrong'] + self::CONFIRM)
                ->assertUnprocessable();
        }
        $this->postJson(self::STAFF, self::CONFIRM + self::INVITE)->assertStatus(429);
        $this->assertNull($target->refresh()->disabled_at);
        Mail::assertNothingSent();
    }

    public function test_resend_observes_cooldown_then_replaces_the_previous_invitation(): void
    {
        $this->postJson(self::STAFF, self::CONFIRM + self::INVITE)->assertCreated();
        $target = AdminUser::whereEmail(self::INVITE['email'])->sole();
        $hash = $target->mfa_activation_hash;
        $this->postJson(self::STAFF."/$target->id/activate", self::CONFIRM)->assertStatus(429);
        $this->assertSame($hash, $target->refresh()->mfa_activation_hash);
        $this->travel(61)->seconds();
        $this->postJson(self::STAFF."/$target->id/activate", self::CONFIRM)->assertOk();
        $this->assertNotSame($hash, $target->refresh()->mfa_activation_hash);
        Mail::assertSentCount(2);
    }

    public function test_failed_email_preserves_existing_factors_and_does_not_create_unreachable_accounts(): void
    {
        config(['app.frontend_url' => 'invalid']);
        $this->postJson(self::STAFF, self::CONFIRM + self::INVITE)->assertStatus(503);
        $this->assertDatabaseCount('admin_users', 1);
        $target = AdminUser::factory()->create(['mfa_recovery_hashes' => ['original']]);
        $secret = $target->mfa_secret;
        $target->createToken('existing', ['admin', 'mfa']);
        $this->postJson(self::STAFF."/$target->id/recover", self::CONFIRM)->assertStatus(503);
        $this->assertSame($secret, $target->refresh()->mfa_secret);
        $this->assertSame(['original'], $target->mfa_recovery_hashes);
        $this->assertTrue($target->tokens()->exists());
        Mail::assertNothingSent();
    }

    public function test_super_admin_authority_and_session_are_rechecked_under_lock(): void
    {
        $session = $this->superAdmin->createToken('staff', ['admin', 'mfa'])->accessToken;
        $this->superAdmin->withAccessToken($session);
        $this->superAdmin->tokens()->delete();
        $this->postJson(self::STAFF, self::CONFIRM + self::INVITE)->assertUnauthorized();
        AdminUser::whereKey($this->superAdmin->id)->update(['job_role' => 'admin']);
        $this->postJson(self::STAFF, self::CONFIRM + self::INVITE)->assertForbidden();
        Mail::assertNothingSent();
        $this->assertDatabaseCount('admin_users', 1);
    }

    public function test_unassigned_account_needs_approval_before_a_super_admin_can_send_activation(): void
    {
        $target = AdminUser::factory()->create(['job_role' => null, 'mfa_secret' => null, 'mfa_last_step' => null]);
        $url = self::STAFF."/$target->id";
        $this->getJson(self::STAFF)->assertJsonPath('staff.1.status', 'unassigned');
        $this->postJson("$url/activate", self::CONFIRM)->assertUnprocessable();
        $this->postJson("$url/assign", ['job_role' => 'admin'] + self::CONFIRM)->assertOk();
        $this->getJson(self::STAFF)->assertJsonPath('staff.1.status', 'pending');
        $this->postJson("$url/recover", self::CONFIRM)->assertUnprocessable();
        Mail::assertNothingSent();
        $this->postJson("$url/activate", self::CONFIRM)->assertOk();
        Mail::assertSent(AdminActivationLink::class, fn ($mail) => $mail->hasTo($target->email)
            && str_contains($mail->activationUrl, '#activation='));
        $this->assertTrue($target->refresh()->mfa_activation_expires_at->isFuture());
        $this->assertTrue(Hash::check('password', $target->password));
        $this->assertFalse($target->invitation_pending);
    }

    public function test_assign_revokes_sessions_and_pending_sign_ins_but_preserves_enrolled_factors(): void
    {
        $target = AdminUser::factory()->create(['challenge_hash' => 'pending', 'mfa_recovery_hashes' => ['recovery']]);
        $secret = $target->mfa_secret;
        $target->createToken('staff', ['admin', 'mfa']);
        $token = Password::broker('admin_users')->createToken($target);
        $url = self::STAFF."/$target->id";
        $this->postJson("$url/activate", self::CONFIRM)->assertUnprocessable();
        $this->postJson("$url/assign", self::CONFIRM + ['job_role' => 'admin'])->assertOk();
        $this->assertSame('admin', $target->refresh()->job_role);
        $this->assertSame($secret, $target->mfa_secret);
        $this->assertSame(['recovery'], $target->mfa_recovery_hashes);
        $this->assertNull($target->challenge_hash);
        $this->assertFalse(Password::broker('admin_users')->tokenExists($target, $token));
        $this->assertFalse($target->tokens()->exists());
        Mail::assertNothingSent();
    }

    public function test_confirmed_lost_device_revokes_the_existing_factors_and_sends_password_protected_activation(): void
    {
        $target = AdminUser::factory()->create(['mfa_recovery_hashes' => ['old'], 'challenge_hash' => 'pending']);
        $target->createToken('staff', ['admin', 'mfa']);
        $this->postJson(self::STAFF."/$target->id/recover", self::CONFIRM)->assertOk();
        $this->assertNull($target->refresh()->mfa_last_step);
        $this->assertNull($target->mfa_secret);
        $this->assertNull($target->mfa_recovery_hashes);
        $this->assertNull($target->challenge_hash);
        $this->assertFalse($target->tokens()->exists());
        $this->assertTrue($target->needsPasswordChange());
        $this->assertTrue(Hash::check('password', $target->password));
        $this->assertFalse($target->invitation_pending);
        Mail::assertSent(AdminActivationLink::class, fn ($mail) => $mail->hasTo($target->email)
            && str_contains($mail->activationUrl, '#activation='));
    }

    public function test_disable_clears_all_access_and_reassignment_requires_a_fresh_invitation(): void
    {
        $target = AdminUser::factory()->create(['mfa_recovery_hashes' => ['old'], 'mfa_activation_hash' => 'old']);
        $target->createToken('staff', ['admin', 'mfa']);
        $url = self::STAFF."/$target->id";
        $this->postJson("$url/disable", self::CONFIRM)->assertOk();
        $this->assertNotNull($target->refresh()->disabled_at);
        $this->assertNull($target->job_role);
        $this->assertNull($target->mfa_activation_hash);
        $this->assertNull($target->mfa_recovery_hashes);
        $this->assertFalse($target->tokens()->exists());
        $this->assertFalse(Hash::check('password', $target->password));
        $this->getJson(self::STAFF)->assertJsonPath('staff.1.status', 'disabled');
        $this->postJson("$url/activate", self::CONFIRM)->assertUnprocessable();
        $this->postJson("$url/assign", self::CONFIRM + ['job_role' => 'admin'])->assertOk();
        $this->assertNull($target->refresh()->disabled_at);
        $this->assertTrue($target->invitation_pending);
        $this->postJson("$url/activate", self::CONFIRM)->assertOk();
        Mail::assertSent(AdminActivationLink::class, fn ($mail) => str_contains($mail->activationUrl, '#invite='));
    }
}
