<?php

namespace Tests\Feature;

use App\Channels\ChannelDrafts;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChannelReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function prepared(): array
    {
        Http::preventStrayRequests();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $product = $this->postJson('/api/admin/products', [
            'name' => 'Baffle filter', 'product_code' => 'BF', 'description' => 'Washable filter.',
            'image' => '/uploads/filter.jpg', 'price' => '£16.00', 'active' => true, 'track_stock' => true,
            'variants' => [['option' => 'Size', 'value' => '495', 'stock' => 5, 'safety_stock' => 1,
                'shipping_weight_kg' => 2, 'shipping_length_cm' => 50, 'shipping_width_cm' => 50, 'shipping_height_cm' => 5]],
        ])->assertCreated()->json();
        $id = $product['variants'][0]['item_id'];
        $product['preparation_changes'] = [[
            'item_id' => $id, 'brand' => 'Example', 'manufacturer' => 'Example Works',
            'gtin' => '036000291452', 'amazon_category' => 'Filters', 'amazon_match' => 'new',
            'amazon_allocated' => 4,
        ]];
        foreach (ChannelDrafts::DESTINATIONS as $channel) {
            $product['channel_changes'][] = ['item_id' => $id, 'channel' => $channel, 'selected' => true];
        }

        return $this->putJson('/api/admin/products/'.$product['id'], $product)->assertOk()->json();
    }

    public function test_one_size_can_be_ready_for_amazon_with_no_website_units_and_an_unfinished_ebay_draft(): void
    {
        $product = $this->prepared();
        $checks = $product['channel_items'][0]['readiness'];
        $this->assertSame([], $checks['amazon-uk']);
        $this->assertContains('Allocate stock to eBay UK.', $checks['ebay-uk']);
        $this->assertContains('Choose a marketplace category.', $checks['ebay-uk']);
        $this->assertSame(['No available stock.'], $checks['google-shopping']);
        $this->assertSame($checks['google-shopping'], $checks['google-ads']);
        $this->assertSame(4, app(ChannelDrafts::class)->checkPending());
        foreach ($checks as $channel => $issues) {
            $this->getJson('/api/admin/sales-channels/'.$channel)->assertOk()
                ->assertJsonPath('items.0.issues', $issues)->assertJsonPath('items.0.status', 'Draft')
                ->assertJsonPath('items.0.checked_at', fn ($time) => is_string($time))
                ->assertJsonPath('items.0.stock_units', $channel === 'amazon-uk' ? 4 : 0)
                ->assertJsonPath('live_count', 0);
        }
        // A later offline snapshot invalidates an earlier decision to create.
        DB::table('channel_candidate_offers')->insert(['channel' => 'amazon-uk', 'sku' => $product['variants'][0]['sku'],
            'listing_id' => 'Offline', 'title' => 'Baffle filter']);
        $this->getJson('/api/admin/sales-channels/amazon-uk')->assertJsonPath('items.0.checked_at', null)
            ->assertJsonPath('items.0.issues', ['Review possible existing listings.']);
        Http::assertNothingSent();
    }

    public function test_oversize_and_specification_flags_do_not_transfer_marketplace_constraints_to_google(): void
    {
        $product = $this->prepared();
        $product['variants'][0]['shipping_length_cm'] = 200;
        $product['specifications'] = ['Specification review' => 'Confirm width.'];
        $product['preparation_changes'] = [['item_id' => $product['variants'][0]['item_id'], 'amazon_allocated' => 2]];
        $checks = $this->putJson('/api/admin/products/'.$product['id'], $product)->assertOk()->json('channel_items.0.readiness');
        $this->assertSame(['Review the product specifications.'], $checks['google-shopping']);
        $this->assertContains('Review delivery for freight or oversized items outside the standard DPD workflow.', $checks['amazon-uk']);
        Http::assertNothingSent();
    }
}
