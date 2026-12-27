<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogueReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_groups_cover_the_entire_catalogue_without_counting_sizes_or_rewriting_rows(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $row = ['option' => 'Size', 'value' => 'Small', 'stock' => 6, 'shipping_weight_kg' => 2];
        $note = ['Specification review' => 'Verify with supplier.'];
        Product::factory()->count(15)->withVariants([$row, $row])->create();
        $duplicate = Product::factory()->withVariants([$row, $row])
            ->create(['product_code' => 'DUP-SM', 'specifications' => $note]);
        Product::factory()->withVariants([$row, $row])->inactive()->create();
        Product::factory()->withVariants([$row, $row])->create(['price_on_request' => true, 'specifications' => $note]);
        Product::factory()->withVariants([$row, array_replace($row, ['shipping_weight_kg' => 8])])->create();
        Product::factory()->withVariants([$row, ['option' => 'Colour', 'value' => 'Steel']])->create();
        Product::factory()->withVariants([['option' => 'Size']])->create();
        $this->postJson('/api/admin/products', [
            'product_code' => 'CHK', 'name' => 'Check sizes', 'price' => '£12.50', 'active' => true,
            'variants' => [$row, array_replace($row, ['value' => 'Large'])], 'specifications' => $note,
        ])->assertCreated();

        $path = '/api/admin/sales-channels/website?catalogue=';
        $this->getJson($path.'review')->assertOk()->assertJsonPath('product_count', 21)
            ->assertJsonPath('total', 21)->assertJsonCount(15, 'items')
            ->assertJsonPath('catalogue_counts', [
                'review' => 20, 'repeated' => 16, 'conflicts' => 2, 'options' => 1, 'specifications' => 2, 'enquiries' => 1,
            ]);
        $this->getJson($path.'repeated&page=2')->assertOk()->assertJsonCount(1, 'items');
        $this->getJson($path.'repeated&search=DUP-SM')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.product_id', $duplicate->id)->assertJsonCount(2, 'items.0.issues')
            ->assertJsonPath('items.0.issues.0', fn ($issue) => str_contains($issue, 'Never add repeated stock'));
        $this->getJson($path.'conflicts')->assertOk()->assertJsonPath('total', 2)
            ->assertSee('packed weight')->assertSee('different option names');
        $this->getJson($path.'specifications')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonFragment(['status' => 'Review specifications']);
        $this->getJson($path.'enquiries')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.status', 'Enquiry')->assertJsonPath('items.0.issues', []);
        $this->getJson($path.'unknown')->assertUnprocessable();
        $this->getJson('/api/admin/sales-channels/amazon-uk?catalogue=review')->assertUnprocessable();
        $this->assertEquals([$row, $row], $duplicate->fresh()->variants);
        $this->assertDatabaseCount('catalog_items', 2);
    }

    public function test_each_draft_shows_its_own_stock_and_rechecks_stale_issues_without_contacting_sellers(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        Http::preventStrayRequests();
        $product = $this->postJson('/api/admin/products', [
            'name' => 'Example filter', 'product_code' => 'FILT', 'active' => true, 'price' => '£12.00',
            'track_stock' => true,
            'variants' => [['option' => 'Size', 'value' => 'Small', 'stock' => 10, 'safety_stock' => 1]],
        ])->assertCreated()->json();
        $id = $product['variants'][0]['item_id'];
        DB::table('catalog_items')->where('id', $id)->update(['held' => 1, 'amazon_allocated' => 3, 'ebay_allocated' => 1]);
        $this->getJson('/api/admin/sales-channels/website')->assertOk()->assertJsonPath('items.0.stock_units', 4);
        foreach (['amazon-uk' => 3, 'ebay-uk' => 1, 'google-shopping' => 4, 'google-ads' => 4] as $channel => $stock) {
            DB::table('channel_listings')->insert([
                'channel' => $channel, 'item_id' => $id, 'issues' => '["stale"]',
                'checked_version' => $product['inventory_version'], 'checked_at' => now(),
            ]);
            $this->getJson('/api/admin/sales-channels/'.$channel)->assertOk()->assertJsonMissing(['stale'])
                ->assertJsonPath('items.0.stock_units', $stock)->assertJsonPath('items.0.checked_at', null)
                ->assertJsonPath('items.0.issues', fn ($issues) => $issues !== [] && ! in_array('stale', $issues));
        }
        Http::assertNothingSent();
    }
}
