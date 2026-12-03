<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Customer;
use App\Models\SiteSetting;
use Database\Seeders\SiteSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminContactNumbersTest extends TestCase
{
    use RefreshDatabase;

    private function setNumber(string $key, string $value): void
    {
        SiteSetting::updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'text', 'group' => 'general']);
    }

    public function test_migration_adds_an_empty_mobile_field_without_changing_the_existing_number(): void
    {
        SiteSetting::where('key', 'contact_mobile')->delete();
        $this->setNumber('contact_phone', '020 7946 0000');
        $migration = require database_path('migrations/2026_12_01_230000_add_contact_mobile_setting.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('site_settings', ['key' => 'contact_phone', 'value' => '020 7946 0000']);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_mobile', 'value' => '', 'type' => 'text', 'group' => 'general']);
        $this->assertSame(1, SiteSetting::where('key', 'contact_mobile')->count());

        $this->setNumber('contact_mobile', '07700 900123');
        $migration->up();
        $migration->down();
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_mobile', 'value' => '07700 900123']);
    }

    public function test_seeding_adds_the_mobile_field_and_preserves_configured_numbers(): void
    {
        SiteSetting::where('key', 'contact_mobile')->delete();
        $this->setNumber('contact_phone', '020 7946 0000');
        $this->seed(SiteSettingsSeeder::class);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_mobile', 'value' => '', 'group' => 'general']);

        $this->setNumber('contact_mobile', '07700 900123');
        $this->seed(SiteSettingsSeeder::class);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_phone', 'value' => '020 7946 0000']);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_mobile', 'value' => '07700 900123']);
    }

    public function test_admin_can_edit_and_read_both_numbers_independently_and_publish_them(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->setNumber('contact_phone', '020 7946 0000');
        $this->setNumber('contact_mobile', '07700 900123');
        $this->getJson('/api/admin/settings')->assertOk()
            ->assertJsonFragment(['key' => 'contact_phone', 'value' => '020 7946 0000'])
            ->assertJsonFragment(['key' => 'contact_mobile', 'value' => '07700 900123']);

        $this->putJson('/api/admin/settings', ['settings' => ['contact_phone' => '020 7946 0001']])
            ->assertOk()->assertJsonPath('updated', ['contact_phone']);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_mobile', 'value' => '07700 900123']);
        $this->putJson('/api/admin/settings', ['settings' => ['contact_mobile' => '07700 900124']])
            ->assertOk()->assertJsonPath('updated', ['contact_mobile']);

        foreach (['/api/admin/settings', '/api/v1/settings'] as $url) {
            $this->getJson($url)->assertOk()
                ->assertJsonFragment(['key' => 'contact_phone', 'value' => '020 7946 0001'])
                ->assertJsonFragment(['key' => 'contact_mobile', 'value' => '07700 900124']);
        }
    }

    public function test_missing_mobile_after_import_is_readable_without_writes_and_created_by_admin_save(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        SiteSetting::where('key', 'contact_mobile')->delete();
        $this->setNumber('contact_phone', '020 7946 0000');
        $count = SiteSetting::count();

        foreach (['/api/admin/settings', '/api/v1/settings'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonFragment([
                'key' => 'contact_mobile', 'value' => '', 'type' => 'text', 'group' => 'general',
            ]);
            $this->assertDatabaseMissing('site_settings', ['key' => 'contact_mobile']);
            $this->assertDatabaseCount('site_settings', $count);
        }

        $this->putJson('/api/admin/settings', ['settings' => ['contact_mobile' => '07700 900123']])
            ->assertOk()->assertJsonPath('updated', ['contact_mobile']);
        $this->assertDatabaseHas('site_settings', [
            'key' => 'contact_mobile', 'value' => '07700 900123', 'type' => 'text', 'group' => 'general',
        ]);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_phone', 'value' => '020 7946 0000']);
        $this->assertDatabaseCount('site_settings', $count + 1);
        $this->getJson('/api/v1/settings')->assertOk()
            ->assertJsonFragment(['key' => 'contact_mobile', 'value' => '07700 900123']);
    }

    public static function invalidMissingNumbers(): array
    {
        return [[str_repeat('1', 81)], [['07700 900123']], [123], [true]];
    }

    #[DataProvider('invalidMissingNumbers')]
    public function test_invalid_mobile_does_not_create_a_missing_setting_or_partially_save(mixed $value): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        SiteSetting::where('key', 'contact_mobile')->delete();
        $this->setNumber('contact_phone', '020 7946 0000');

        $this->putJson('/api/admin/settings', ['settings' => [
            'contact_phone' => '020 7946 0001', 'contact_mobile' => $value,
        ]])->assertUnprocessable()->assertJsonValidationErrors('settings.contact_mobile');
        $this->assertDatabaseMissing('site_settings', ['key' => 'contact_mobile']);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_phone', 'value' => '020 7946 0000']);
    }

    public function test_guest_and_customer_cannot_create_the_missing_mobile_setting(): void
    {
        SiteSetting::where('key', 'contact_mobile')->delete();
        $payload = ['settings' => ['contact_mobile' => '07700 900123']];
        $this->putJson('/api/admin/settings', $payload)->assertUnauthorized();
        $this->actingAs(Customer::factory()->create(), 'sanctum');
        $this->putJson('/api/admin/settings', $payload)->assertForbidden();
        $this->assertDatabaseMissing('site_settings', ['key' => 'contact_mobile']);
    }

    public function test_mobile_fallback_does_not_allow_other_missing_keys_to_be_created(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $keys = ['contact_mobile', 'unknown_setting', 'company_phone', 'qa_bootstrap_version'];
        SiteSetting::whereIn('key', $keys)->delete();

        $this->putJson('/api/admin/settings', ['settings' => array_fill_keys($keys, '07700 900123')])
            ->assertOk()->assertJsonPath('updated', ['contact_mobile']);
        foreach (array_slice($keys, 1) as $key) {
            $this->assertDatabaseMissing('site_settings', ['key' => $key]);
        }
    }

    public function test_prohibited_payload_cannot_create_the_missing_mobile_setting(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        SiteSetting::whereIn('key', ['contact_mobile', 'bank_transfer_accounts'])->delete();
        $this->putJson('/api/admin/settings', ['settings' => [
            'contact_mobile' => '07700 900123', 'bank_transfer_accounts' => '[]',
        ]])->assertUnprocessable()->assertJsonValidationErrors('settings.bank_transfer_accounts');
        $this->assertDatabaseMissing('site_settings', ['key' => 'contact_mobile']);
        $this->assertDatabaseMissing('site_settings', ['key' => 'bank_transfer_accounts']);
    }

    public function test_fallback_does_not_override_the_group_or_value_of_an_existing_protected_setting(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        SiteSetting::where('key', 'contact_mobile')->update(['value' => '07700 900123', 'group' => 'system']);
        $this->putJson('/api/admin/settings', ['settings' => ['contact_mobile' => '07700 900124']])
            ->assertOk()->assertJsonPath('updated', []);
        $this->assertDatabaseHas('site_settings', [
            'key' => 'contact_mobile', 'value' => '07700 900123', 'group' => 'system',
        ]);
    }

    public static function blankNumbers(): array
    {
        return [[''], [null]];
    }

    #[DataProvider('blankNumbers')]
    public function test_mobile_can_be_cleared_without_changing_the_landline(?string $value): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->setNumber('contact_phone', '020 7946 0000');
        $this->setNumber('contact_mobile', '07700 900123');
        $this->putJson('/api/admin/settings', ['settings' => ['contact_mobile' => $value]])->assertOk();
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_phone', 'value' => '020 7946 0000']);
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonFragment(['key' => 'contact_mobile', 'value' => '']);
    }

    public function test_overlong_mobile_rejects_the_entire_update(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->setNumber('contact_phone', '020 7946 0000');
        $this->setNumber('contact_mobile', '07700 900123');
        $this->putJson('/api/admin/settings', ['settings' => [
            'contact_phone' => '020 7946 0001', 'contact_mobile' => str_repeat('1', 81),
        ]])->assertUnprocessable()->assertJsonValidationErrors('settings.contact_mobile');
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_phone', 'value' => '020 7946 0000']);
        $this->assertDatabaseHas('site_settings', ['key' => 'contact_mobile', 'value' => '07700 900123']);
    }
}
