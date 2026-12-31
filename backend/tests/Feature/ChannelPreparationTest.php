<?php

namespace Tests\Feature;

use App\Inventory\InventoryReservations;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ChannelPreparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function product(string $code = 'BF'): array
    {
        return $this->postJson('/api/admin/products', [
            'name' => 'Filter', 'product_code' => $code, 'price' => '£17.00', 'active' => true, 'track_stock' => true,
            'variants' => [
                ['option' => 'Size', 'value' => '495', 'price' => '£17.00', 'stock' => 10, 'safety_stock' => 1],
                ['option' => 'Size', 'value' => '445', 'price' => '£16.00', 'stock' => 2],
            ],
        ])->assertCreated()->json();
    }

    private function save(array $product, array $patch, array $selections = [])
    {
        $id = $product['variants'][0]['item_id'];
        $product['preparation_changes'] = [$patch + ['item_id' => $id]];
        foreach ($selections as $channel => $selected) {
            $product['channel_changes'][] = ['item_id' => $id, 'channel' => $channel, 'selected' => $selected];
        }

        return $this->putJson('/api/admin/products/'.$product['id'], $product);
    }

    public function test_both_channels_can_offer_the_full_count_and_a_limit_survives_sales_until_all_is_selected(): void
    {
        $product = $this->product();
        $product['variants'][0]['stock'] = 9;
        $id = $product['variants'][0]['item_id'];
        $drafts = ['amazon-uk' => true, 'ebay-uk' => true];
        $saved = $this->save($product, [], $drafts)->assertOk()->json();
        $context = collect($saved['channel_items'])->sole('item_id', $id);
        $this->assertSame(['amazon' => null, 'ebay' => null], $context['stock_limits']);
        $this->assertSame(8, $context['preparation']['amazon_allocated']);
        $this->assertSame(8, $context['preparation']['ebay_allocated']);
        $saved = $this->save($saved, ['amazon_allocated' => 8, 'ebay_allocated' => 8])->assertOk()
            ->assertJsonPath('variants.0.available_stock', 8)->json();
        $this->save($saved, ['ebay_allocated' => 9])->assertUnprocessable();
        $saved['variants'][0]['stock'] = 4;
        $saved = $this->save($saved, ['amazon_allocated' => 0])->assertOk()->json();
        $context = collect($saved['channel_items'])->sole('item_id', $id);
        $this->assertSame(['amazon' => 0, 'ebay' => 8], $context['stock_limits']);
        $this->assertSame(3, $context['preparation']['ebay_allocated']);
        $this->assertSame(0, $context['preparation']['amazon_allocated']);
        $saved['variants'][0]['stock'] = 11;
        $saved = $this->save($saved, ['amazon_allocated' => null])->assertOk()->json();
        $context = collect($saved['channel_items'])->sole('item_id', $id);
        $this->assertSame(8, $context['preparation']['ebay_allocated']);
        $this->assertSame(10, $context['preparation']['amazon_allocated']);
        $this->assertSame(2, $saved['variants'][1]['available_stock']);
        Http::assertNothingSent();
    }

    public function test_draft_plans_leave_checkout_stock_available_and_respect_holds_and_safety_stock(): void
    {
        $product = $this->product();
        $id = $product['variants'][0]['item_id'];
        $drafts = ['amazon-uk' => true, 'ebay-uk' => true, 'google-shopping' => true, 'google-ads' => true];
        $patch = ['amazon_allocated' => 4, 'ebay_allocated' => 3, 'unit_cost_pence' => 0];
        $saved = $this->save($product, $patch, $drafts)->assertOk()
            ->assertJsonPath('variants.0.stock', 10)->assertJsonPath('variants.0.available_stock', 9)
            ->assertJsonPath('variants.1.available_stock', 2)->assertJsonPath('stock_quantity', 11)->json();
        $this->getJson('/api/v1/products/'.$product['id'])->assertOk()
            ->assertJsonPath('variants.0.stock', 9)->assertJsonPath('variants.1.stock', 2)
            ->assertJsonMissingPath('channel_items')->assertJsonMissing(['unit_cost_pence' => 0]);
        $this->assertDatabaseHas('channel_listings', ['item_id' => $id, 'channel' => 'amazon-uk', 'planned_units' => 4]);
        $this->assertDatabaseHas('channel_listings', ['item_id' => $id, 'channel' => 'ebay-uk', 'planned_units' => 3]);
        $this->assertDatabaseHas('channel_item_profiles', ['item_id' => $id, 'unit_cost_pence' => 0]);
        $this->assertDatabaseHas('channel_events', ['item_id' => $id, 'action' => 'save_preparation', 'revision' => $saved['inventory_version']]);

        $line = ['product_id' => $product['id'], 'inventory_item_id' => $id, 'variant_details' => ['Size' => ['value' => '495']]];
        $inventory = app(InventoryReservations::class);
        $this->assertTrue($inventory->reserveCard([$line + ['quantity' => 2]], 'attempt-1', 'intent-1'));
        try {
            $inventory->reserveCard([$line + ['quantity' => 8]], 'attempt-2', 'intent-2');
            $this->fail('Checkout must respect held and safety stock.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        $this->save($saved, ['amazon_allocated' => 1])->assertConflict();
        $current = $this->getJson('/api/admin/products/'.$product['id'])->assertOk()->json();
        $this->save($current, ['amazon_allocated' => 8])->assertUnprocessable();
        $this->assertSame(7, $current['variants'][0]['available_stock']);
        $this->save($current, ['amazon_match' => 'external'])->assertUnprocessable();
        $this->assertDatabaseHas('catalog_items', ['id' => $id, 'held' => 2, 'amazon_allocated' => 0, 'ebay_allocated' => 0]);
        $this->assertDatabaseHas('channel_listings', ['item_id' => $id, 'channel' => 'ebay-uk']);
        $current['variants'][0]['stock'] = 8;
        $this->save($current, ['ebay_allocated' => 0], ['ebay-uk' => false])->assertOk()->assertJsonPath('variants.0.available_stock', 5);
        $this->assertDatabaseMissing('channel_listings', ['item_id' => $id, 'channel' => 'ebay-uk']);
        Http::assertNothingSent();
    }

    public function test_partial_changes_stay_private_preserve_zero_costs_and_follow_the_exact_item(): void
    {
        $product = $this->product();
        $id = $product['variants'][0]['item_id'];
        $saved = $this->save($product, [
            'brand' => 'Filter Co', 'manufacturer' => 'Example', 'mpn' => 'A-1', 'gtin' => '036000291452',
            'amazon_category' => 'Filters', 'ebay_category' => '1234', 'unit_cost_pence' => 500,
            'packaging_pence' => 0, 'shipping_cost_pence' => 150, 'amazon_fee_bps' => 1234, 'ebay_fee_bps' => 0,
            'amazon_match' => 'new', 'ebay_match' => 'external',
        ])->assertOk()->json();
        $saved['variants'] = array_reverse($saved['variants']);
        $this->save($saved, ['item_id' => $id, 'unit_cost_pence' => null])->assertOk();
        $page = $this->getJson('/api/admin/products?search=BF')->assertOk()->json('data.0.channel_items');
        $profiles = collect($page)->pluck('preparation', 'item_id');
        $this->assertNull($profiles[$id]['unit_cost_pence']);
        $this->assertSame('036000291452', $profiles[$id]['gtin']);
        $this->assertSame(0, $profiles[$id]['packaging_pence']);
        $this->assertSame(1234, $profiles[$id]['amazon_fee_bps']);
        $this->assertNull($profiles[$saved['variants'][0]['item_id']]['brand']);
        $this->postJson('/api/admin/products/'.$product['id'].'/duplicate')->assertCreated()
            ->assertJsonPath('channel_items.0.preparation.amazon_match', 'unreviewed')->assertJsonMissing(['brand' => 'Filter Co']);
        $this->getJson('/api/v1/products/'.$product['id'])->assertOk()
            ->assertJsonMissing(['brand' => 'Filter Co'])->assertJsonMissing(['amazon_fee_bps' => 1234]);
        Http::assertNothingSent();
    }

    public function test_editor_knows_when_shared_details_would_affect_an_approved_google_listing(): void
    {
        $product = $this->product();
        $id = $product['variants'][0]['item_id'];
        $this->save($product, ['brand' => 'Filter Co'], ['google-shopping' => true])->assertOk()
            ->assertJsonPath('channel_items.0.has_approved_listing', false);
        DB::table('channel_listings')->where('item_id', $id)->update(['approved_at' => now()]);
        $items = $this->getJson('/api/admin/products?search=BF')->assertOk()->json('data.0.channel_items');
        $this->assertTrue(collect($items)->sole('item_id', $id)['has_approved_listing']);
        $this->assertFalse(collect($items)->sole('item_id', $product['variants'][1]['item_id'])['has_approved_listing']);
        Http::assertNothingSent();
    }

    public function test_invalid_changes_roll_back_the_entire_product_drafts_and_balances(): void
    {
        $product = $this->product();
        $other = $this->product('OTHER');
        $product['name'] = 'Must roll back';
        foreach ([
            ['gtin' => '036000291453'], ['gtin' => '00000000'], ['gtin' => '1234'], ['gtin' => 4006381333931],
            ['item_id' => $other['variants'][0]['item_id']], ['amazon_allocated' => -1], ['ebay_allocated' => 1],
            ['amazon_allocated' => 10], ['amazon_allocated' => 1.5], ['google_allocated' => 1],
            ['unit_cost_pence' => -1], ['ebay_fee_bps' => 10001], ['amazon_match' => 'publish'], ['amazon_listing_id' => 'arbitrary'],
        ] as $patch) {
            $this->save($product, $patch, ['amazon-uk' => true])->assertUnprocessable();
        }
        $row = ['item_id' => $product['variants'][0]['item_id'], 'brand' => 'Bad'];
        $this->putJson('/api/admin/products/'.$product['id'], $product + ['preparation_changes' => [$row, $row]])->assertUnprocessable();
        $product['track_stock'] = false;
        $this->save($product, ['amazon_allocated' => 1], ['amazon-uk' => true])->assertUnprocessable();
        unset($product['inventory_version']);
        $this->save($product, ['brand' => 'Brand'])->assertUnprocessable();
        $this->assertDatabaseMissing('products', ['name' => 'Must roll back']);
        $this->assertDatabaseCount('channel_listings', 0);
        $this->assertDatabaseCount('channel_item_profiles', 0);
        $this->assertDatabaseCount('channel_events', 0);
    }

    public function test_conflicting_barcodes_block_links_and_duplicate_offers_but_do_not_prevent_stock_release(): void
    {
        $product = $this->product();
        $id = $product['variants'][0]['item_id'];
        $offer = ['channel' => 'amazon-uk', 'sku' => $product['variants'][0]['sku'], 'gtin' => '4006381333931',
            'listing_id' => 'A1', 'title' => 'Example'];
        DB::table('channel_candidate_offers')->insert($offer);
        $link = ['amazon_match' => 'link', 'amazon_listing_id' => 'A1'];
        $saved = $this->save($product, $link + [
            'gtin' => $offer['gtin'], 'amazon_allocated' => 3, 'ebay_allocated' => 1, 'ebay_match' => 'new',
        ], ['amazon-uk' => true, 'ebay-uk' => true])->assertOk()->json();
        DB::table('channel_candidate_offers')->where('channel', 'amazon-uk')->update(['gtin' => '036000291452']);
        DB::table('channel_candidate_offers')->insert(array_replace($offer, ['channel' => 'ebay-uk']));
        $item = collect($this->getJson('/api/admin/products/'.$product['id'])->json('channel_items'))->firstWhere('item_id', $id);
        $this->assertTrue($item['matches']['amazon-uk'][0]['conflict']);
        $this->save($saved, $link)->assertUnprocessable();
        $this->save($saved, ['amazon_match' => 'new'])->assertUnprocessable();
        $this->save($saved, ['amazon_allocated' => 4])->assertUnprocessable();
        $this->save($saved, ['amazon_allocated' => 0, 'ebay_allocated' => 0], ['amazon-uk' => false, 'ebay-uk' => false])
            ->assertOk()->assertJsonPath('variants.0.available_stock', 9);
        $this->assertDatabaseCount('channel_listings', 0);
        Http::assertNothingSent();
    }

    public function test_matching_is_explicit_channel_scoped_unique_and_rechecked_when_saving(): void
    {
        $product = $this->product();
        $other = $this->product('OTHER');
        $id = $product['variants'][0]['item_id'];
        $gtin = '4006381333931';
        DB::table('channel_candidate_offers')->insert([
            ['channel' => 'amazon-uk', 'sku' => $product['variants'][0]['sku'], 'gtin' => $gtin, 'listing_id' => 'A1', 'title' => 'Example'],
            ['channel' => 'ebay-uk', 'sku' => 'unrelated', 'gtin' => null, 'listing_id' => 'E1', 'title' => 'Filter'],
        ]);
        $saved = $this->save($product, ['gtin' => $gtin])->assertOk()->json();
        $item = collect($saved['channel_items'])->firstWhere('item_id', $id);
        $this->assertSame('unreviewed', $item['preparation']['amazon_match']);
        $this->assertSame(['A1'], array_column($item['matches']['amazon-uk'], 'listing_id'));
        $this->assertSame([], $item['matches']['ebay-uk']);
        $this->save($saved, ['amazon_match' => 'new'])->assertUnprocessable();
        $this->save($saved, ['amazon_match' => 'link', 'amazon_listing_id' => 'E1'])->assertUnprocessable();
        $this->save($saved, ['ebay_match' => 'link', 'ebay_listing_id' => 'A1'])->assertUnprocessable();
        $link = ['amazon_match' => 'link', 'amazon_listing_id' => 'A1'];
        $linked = $this->save($saved, $link)->assertOk()->json();
        $this->save($other, $link + ['gtin' => $gtin])->assertUnprocessable();
        $this->assertDatabaseHas('channel_item_profiles', ['item_id' => $id, 'amazon_listing_id' => 'A1']);
        $this->putJson('/api/admin/products/'.$product['id'], array_replace($linked, ['product_code' => 'NEW']))->assertUnprocessable();
        $this->save($linked, ['amazon_match' => 'external'])->assertOk();
        $this->assertDatabaseHas('channel_item_profiles', ['item_id' => $id, 'amazon_listing_id' => null]);
        $this->save($other, $link + ['gtin' => $gtin])->assertUnprocessable();
        DB::table('channel_candidate_offers')->where('listing_id', 'A1')->delete();
        $this->save($this->getJson('/api/admin/products/'.$product['id'])->json(), $link)->assertUnprocessable();
        Http::assertNothingSent();
    }
}
