<?php

namespace Tests\Feature;

use App\Channels\ChannelDrafts;
use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SalesChannelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function filter(string $code = 'BF'): array
    {
        return $this->postJson('/api/admin/products', [
            'product_code' => $code, 'name' => 'Baffle filter', 'price' => '£16.00', 'active' => true,
            'variants' => [['option' => 'Size', 'value' => '495 mm', 'price' => '£17.00'],
                ['option' => 'Size', 'value' => '445 mm', 'price' => '£16.00']],
        ])->assertCreated()->json();
    }

    public function test_channel_views_are_private_and_include_all_website_products_without_fabricating_offers(): void
    {
        $this->getJson('/api/admin/sales-channels/website')->assertUnauthorized();
        $this->admin();
        $this->filter();
        Product::factory()->create(['price_on_request' => true, 'active' => true]);
        Product::factory()->create(['active' => false]);
        $this->getJson('/api/admin/sales-channels/website')->assertOk()->assertJsonPath('product_count', 2)
            ->assertJsonPath('item_count', 3)->assertJsonFragment(['status' => 'Enquiry']);
        $this->getJson('/api/admin/sales-channels/website?search=BF-495')->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.price_pence', 1700);
        foreach (ChannelDrafts::DESTINATIONS as $channel) {
            $this->getJson("/api/admin/sales-channels/$channel")->assertOk()->assertJsonPath('connected', false)
                ->assertJsonPath('total', 0)->assertJsonPath('live_count', 0);
        }
        $this->getJson('/api/admin/sales-channels/invalid')->assertNotFound();
    }

    public function test_drafts_hold_exact_size_and_price_are_checked_once_and_cannot_go_live(): void
    {
        $this->admin();
        Http::preventStrayRequests();
        $saved = $this->filter();
        $item = $saved['variants'][0]['item_id'];
        $url = '/api/admin/products/'.$saved['id'];
        $change = ['item_id' => $item, 'selected' => true, 'channel' => 'amazon-uk', 'price_override_pence' => 2100];
        $saved['channel_changes'] = [$change, ['item_id' => $item, 'channel' => 'google-shopping', 'selected' => true]];
        $updated = $this->putJson($url, $saved)->assertOk()->json();
        $this->putJson($url, $saved)->assertConflict();
        $this->assertDatabaseCount('channel_events', 2);
        $this->getJson('/api/admin/sales-channels/amazon-uk')->assertJsonPath('items.0.price_pence', 2100)
            ->assertJsonPath('items.0.status', 'Draft')->assertJsonPath('items.0.item_id', $item)
            ->assertJsonPath('items.0.issues.0', 'Count stock and enable Track Stock.');
        $this->getJson('/api/admin/sales-channels/google-shopping')->assertJsonPath('items.0.price_pence', 1700);
        $this->artisan('channels:check-drafts')->assertSuccessful();
        $this->assertSame(0, app(ChannelDrafts::class)->checkPending());
        $this->assertDatabaseCount('channel_events', 4);
        $this->getJson('/api/admin/sales-channels/google-shopping')->assertJsonPath('items.0.checked_at', fn ($time) => is_string($time));
        $this->getJson('/api/v1/products/'.$saved['slug'])->assertOk()->assertJsonMissingPath('channel_items')
            ->assertJsonMissingPath('variants.0.item_id')->assertJsonMissing(['channel' => 'amazon-uk']);
        $this->postJson($url.'/duplicate')->assertCreated()->assertJsonPath('channel_items.0.drafts', []);
        $this->deleteJson($url)->assertUnprocessable();
        $updated['variants'] = array_reverse($updated['variants']);
        $updated['quantity_price_tiers'] = [['min_quantity' => 1, 'max_quantity' => 2, 'price' => 15.5]];
        $updated = $this->putJson($url, $updated)->assertOk()->assertJsonPath('variants.1.item_id', $item)->json();
        $this->getJson('/api/admin/sales-channels/google-shopping')->assertJsonPath('items.0.price_pence', 1550);
        $updated['channel_changes'] = [['item_id' => $item, 'selected' => false, 'channel' => 'amazon-uk']];
        $this->putJson($url, $updated)->assertOk();
        $this->assertDatabaseCount('channel_listings', 1);
        $this->assertSame(1, app(ChannelDrafts::class)->checkPending());
        $this->getJson('/api/admin/sales-channels/amazon-uk')->assertJsonPath('total', 0);
        Http::assertNothingSent();
    }

    public function test_product_and_changes_are_atomic_and_reject_foreign_ids_unexpected_fields_and_google_overrides(): void
    {
        $this->admin();
        $saved = $this->filter();
        $other = $this->filter('SAMPLE');
        $url = '/api/admin/products/'.$saved['id'];
        $change = ['item_id' => $saved['variants'][0]['item_id'], 'selected' => true, 'channel' => 'ebay-uk'];
        $saved['name'] = 'Invalid save';
        foreach ([
            [$change + ['status' => 'active']], [$change + ['price_override_pence' => 0]],
            [array_replace($change, ['channel' => 'google-shopping', 'price_override_pence' => 100])],
            [$change, $change], [$change, array_replace($change, ['item_id' => $other['variants'][0]['item_id']])],
        ] as $changes) {
            $this->putJson($url, $saved + ['channel_changes' => $changes])->assertUnprocessable();
        }
        unset($saved['inventory_version']);
        $this->putJson($url, $saved + ['channel_changes' => [$change]])->assertUnprocessable();
        $this->assertDatabaseMissing('products', ['name' => 'Invalid save']);
        $this->assertDatabaseCount('channel_events', 0);
        $this->assertDatabaseCount('channel_listings', 0);
    }

    public function test_london_dst_summary_and_order_list_share_placement_refunds_filters_and_google_subset(): void
    {
        $this->admin();
        $this->travelTo(now()->parse('2026-03-29 16:00:00 UTC'));
        $order = fn ($amount, $extra = []) => Order::factory()->paid()->create($extra + ['total' => $amount, 'refunded_amount' => 0]);
        $shopping = $order(17, ['order_attribution' => 'google_free', 'placed_at' => '2026-03-29 22:59:59']);
        $order(16, ['shipping_metadata' => ['fulfilment_method' => 'click_collect']]);
        $order(30, ['placed_at' => '2026-03-29 23:00:00']);
        $market = $order(25, ['order_channel' => 'amazon-uk', 'payment_status' => 'partially_refunded',
            'refunded_amount' => 5, 'external_order_ref' => 'MARKET-A']);
        $order(22, ['order_channel' => 'ebay-uk', 'fulfilment_owner' => 'marketplace']);
        foreach (['website' => [2, 3300, 1], 'google-shopping' => [1, 1700, 1],
            'amazon-uk' => [1, 2000, 1], 'ebay-uk' => [1, 2200, 0]] as $view => [$count, $sales, $pending]) {
            $summary = $this->getJson('/api/admin/sales-channels/'.$view)->assertOk()->assertJsonPath('orders.total', $count)
                ->assertJsonPath('orders.sales_pence', $sales)->assertJsonPath('orders.awaiting_dispatch', $pending)
                ->assertJsonPath('orders.filters.from', '2026-03-23')->assertJsonMissingPath('orders.recent.0.customer_email')->json('orders');
            $this->getJson('/api/admin/orders?'.http_build_query($summary['filters']))->assertOk()->assertJsonPath('total', $count);
        }
        $this->getJson('/api/admin/orders?channel=website&attribution=google_shopping')->assertJsonPath('data.0.id', $shopping->id);
        $this->getJson('/api/admin/orders?channel=ebay-uk&attribution=google_shopping')->assertUnprocessable();
        $this->getJson('/api/admin/orders?from=2026-01-02&through=2026-01-01')->assertUnprocessable();
        $this->getJson('/api/admin/orders?channel=amazon-uk&search=MARKET-A')->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $market->id)->assertJsonMissingPath('data.0.customer_email');
        $this->getJson('/api/admin/orders/'.$market->id)->assertJsonPath('external_order_ref', 'MARKET-A')->assertJsonMissingPath('shipping_address');
        $this->postJson('/api/admin/orders/'.$market->id.'/refund')->assertForbidden();
        $this->postJson('/api/admin/orders/'.$market->id.'/shipping/label')->assertForbidden();
        $this->deleteJson('/api/admin/orders/'.$market->id)->assertForbidden();
    }
}
