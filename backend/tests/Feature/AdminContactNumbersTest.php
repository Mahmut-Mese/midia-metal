<?php

namespace Tests\Feature;

use App\Models\AdminUser;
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
