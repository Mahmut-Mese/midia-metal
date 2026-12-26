<?php

namespace Tests\Feature;

use App\Inventory\CatalogInventory;
use App\Inventory\ProductCodes;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ProductCodeTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '2000 mm stainless steel double-bowl sink top with right-hand drainer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    public function test_recommending_a_code_never_writes_and_new_products_require_an_explicit_choice(): void
    {
        $url = '/api/admin/product-code-recommendation?name='.urlencode(self::NAME);
        $this->getJson($url)->assertOk()->assertJsonPath('code', 'SINK-2000-RH');
        $draft = ['name' => self::NAME, 'price' => '£650', 'variants' => [['option' => 'Size', 'value' => 'Standard']]];
        $this->postJson('/api/admin/products', $draft)->assertUnprocessable()->assertJsonValidationErrors('product_code');
        $this->postJson('/api/admin/products', $draft + ['product_code' => 'invalid code'])->assertUnprocessable();
        $this->assertDatabaseCount('products', 0);
        $saved = $this->postJson('/api/admin/products', $draft + ['product_code' => ' sink-2000-rh '])->assertCreated()
            ->assertJsonPath('product_code', 'SINK-2000-RH')->assertJsonPath('variants.0.sku', 'SINK-2000-RH')->json();
        $this->getJson($url)->assertJsonPath('code', 'SINK-2000-RH-2');
        $this->getJson($url.'&product_id='.$saved['id'])->assertJsonPath('code', 'SINK-2000-RH');
        $this->postJson('/api/admin/products', $draft + ['product_code' => 'sink-2000-rh'])->assertUnprocessable();
        $this->postJson('/api/admin/products/'.$saved['id'].'/duplicate')->assertCreated()->assertJsonPath('product_code', null);
    }

    public function test_sizes_have_distinct_codes_and_a_product_edit_keeps_the_item_ids(): void
    {
        $draft = ['product_code' => 'BF', 'name' => 'Baffle filter', 'price' => '£30',
            'variants' => [['option' => 'Size', 'value' => 'Size : H 495 x W 395 x D 47mm (20" x 16")'],
                ['option' => 'Size', 'value' => '495 × 495 mm']]];
        $saved = $this->postJson('/api/admin/products', $draft)->assertCreated()
            ->assertJsonPath('variants.0.sku', 'BF-495X395X47')->json();
        $this->postJson('/api/admin/products', $draft + ['price_on_request' => true])->assertUnprocessable();
        $saved['product_code'] = 'BF2';
        $this->putJson('/api/admin/products/'.$saved['id'], $saved)->assertOk()
            ->assertJsonPath('variants.0.sku', 'BF2-495X395X47')->assertJsonPath('variants.0.item_id', $saved['variants'][0]['item_id']);
        $this->assertDatabaseHas('inventory_skus', ['sku' => 'BF-495X395X47']);
        $this->postJson('/api/admin/products', ['name' => 'Different product', 'price_on_request' => true,
            'product_code' => 'BF-495X395X47'])->assertUnprocessable();
        $this->assertLessThanOrEqual(40, strlen(app(ProductCodes::class)->item(str_repeat('X', 40), ['Size' => str_repeat('Y', 60)], true)));
    }

    public function test_reviewed_conversion_preserves_balances_and_leaves_ambiguous_rows_unenrolled(): void
    {
        $item = Product::factory()->tracked(8)->create(['name' => 'Fläkt Woods WX571459 axial fan']);
        app(CatalogInventory::class)->initialise($item->id, true);
        $stock = $item->catalogItems()->sole();
        $sink = Product::factory()->combination([], [['attributes' => []], ['attributes' => []]])->create(['name' => self::NAME, 'product_code' => 'Right Drainer']);
        $this->assertSame(0, Artisan::call('inventory:recommend-codes'));
        preg_match('/Digest ([a-f0-9]{64})/', Artisan::output(), $matches);
        $this->artisan('inventory:recommend-codes --apply=stale')->assertFailed();
        $this->assertSame('Right Drainer', $sink->refresh()->product_code);
        $original = app()->storagePath();
        $temp = sys_get_temp_dir().'/codes-'.bin2hex(random_bytes(8));
        try {
            app()->useStoragePath($temp);
            $this->artisan('inventory:recommend-codes --apply='.$matches[1])->assertSuccessful();
            $this->assertSame(8, $stock->fresh()->on_hand);
            $this->assertSame('WX571459', $stock->fresh()->sku);
            $this->assertSame('SINK-2000-RH', $sink->refresh()->product_code);
            $this->assertCount(0, $sink->catalogItems);
            $this->assertSame(0, $sink->inventory_version);
            $this->putJson('/api/admin/products/'.$sink->id, ['name' => self::NAME, 'product_code' => 'SPECIAL-RH', 'price' => '£650',
                'variants' => $sink->variants, 'variant_mode' => 'combination'])->assertOk()->assertJsonPath('product_code', 'SPECIAL-RH')
                ->assertJsonStructure(['inventory_review']);
        } finally {
            app()->useStoragePath($original);
            File::deleteDirectory($temp);
        }
    }
}
