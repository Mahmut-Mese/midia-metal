<?php

namespace Tests\Feature;

use App\Channels\ChannelDrafts;
use App\Models\AdminUser;
use App\Models\ChannelListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class InitialChannelDraftsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/products';

    private function product(): array
    {
        return [
            'name' => 'Baffle filter', 'product_code' => 'BF', 'price' => '£16.00', 'active' => true,
            'variants' => [
                ['option' => 'Size', 'value' => '495 mm', 'price' => '£17.00'],
                ['option' => 'Size', 'value' => '445 mm', 'price' => '£16.00'],
            ],
        ];
    }

    public function test_one_post_creates_checked_local_drafts_for_each_new_size_and_nothing_external(): void
    {
        Http::preventStrayRequests();
        $this->actingAs($admin = AdminUser::factory()->create(), 'sanctum');
        $created = $this->postJson(self::URL, $this->product() + [
            'initial_channels' => [
                ['channel' => 'amazon-uk', 'price_override_pence' => 2100],
                ['channel' => 'ebay-uk', 'price_override_pence' => null],
                ['channel' => 'google-shopping'], ['channel' => 'google-ads'],
            ],
        ])->assertCreated()->assertJsonCount(2, 'channel_items')->assertJsonMissingPath('initial_channels')->json();

        $this->assertDatabaseCount('channel_listings', 8);
        $this->assertDatabaseCount('channel_events', 16);
        $this->assertDatabaseCount('channel_item_profiles', 0);
        $this->assertSame(0, app(ChannelDrafts::class)->checkPending());
        foreach ($created['variants'] as $index => $variant) {
            $id = $variant['item_id'];
            $item = collect($created['channel_items'])->sole('item_id', $id);
            $this->assertCount(4, $item['drafts']);
            $this->assertSame($index === 0 ? 1700 : 1600, $item['website_price_pence']);
            $this->assertDatabaseHas('catalog_items', [
                'product_id' => $created['id'], 'id' => $id, 'amazon_allocated' => 0, 'ebay_allocated' => 0,
            ]);
            foreach (ChannelDrafts::DESTINATIONS as $channel) {
                $key = ['item_id' => $id, 'channel' => $channel];
                $listing = ChannelListing::where($key)->sole();
                $this->assertSame($channel === 'amazon-uk' ? 2100 : null, $listing->price_override_pence);
                $this->assertSame($created['inventory_version'], $listing->checked_version);
                $this->assertNotNull($listing->checked_at);
                $this->assertSame($item['readiness'][$channel], $listing->issues);
                $this->assertContains('Count stock and enable Track Stock.', $listing->issues);
                $this->assertDatabaseHas('channel_events', $key + ['admin_id' => $admin->id, 'action' => 'save_draft']);
                $this->assertDatabaseHas('channel_events', $key + ['action' => 'check_draft']);
            }
        }
        $this->getJson('/api/admin/sales-channels/google-ads')->assertOk()->assertJsonPath('live_count', 0)
            ->assertJsonPath('items.0.status', 'Draft')->assertJsonPath('items.0.checked_at', fn ($time) => is_string($time));
        $this->getJson('/api/v1/products/'.$created['slug'])->assertOk()->assertJsonMissingPath('initial_channels')
            ->assertJsonMissingPath('channel_items')->assertJsonMissing(['channel' => 'google-ads']);
        Http::assertNothingSent();
    }

    public function test_combination_drafts_use_real_ids_and_remain_editable_by_size_with_stale_save_protection(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $saved = $this->postJson(self::URL, array_replace($this->product(), [
            'variant_mode' => 'combination', 'variant_options' => ['Size', 'Finish'], 'track_stock' => true,
            'variants' => [
                ['attributes' => ['Size' => '440', 'Finish' => 'Brushed'], 'stock' => 0],
                ['attributes' => ['Finish' => 'Polished', 'Size' => '440'], 'stock' => 3],
            ],
            'initial_channels' => [['channel' => 'google-shopping']],
        ]))->assertCreated()->json();
        $id = $saved['variants'][0]['item_id'];
        $other = $saved['variants'][1]['item_id'];
        $this->assertContains('No available stock.', ChannelListing::where('item_id', $id)->sole()->issues);
        $this->assertNotContains('No available stock.', ChannelListing::where('item_id', $other)->sole()->issues);
        $this->assertDatabaseCount('channel_listings', 2);

        $url = self::URL.'/'.$saved['id'];
        $this->putJson($url, $saved + ['initial_channels' => [['channel' => 'amazon-uk']]])->assertUnprocessable();
        $saved['variants'] = array_reverse($saved['variants']);
        $saved['channel_changes'] = [['item_id' => $id, 'channel' => 'google-shopping', 'selected' => false]];
        $this->putJson($url, $saved)->assertOk();
        $this->putJson($url, $saved)->assertConflict();
        $this->assertDatabaseCount('channel_listings', 1);
        $this->assertDatabaseHas('channel_listings', ['item_id' => $other, 'channel' => 'google-shopping']);
    }

    public function test_new_combinations_keep_independent_prices_and_shared_limits_on_their_first_save(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $row = static fn ($colour, $size, $price) => [
            'attributes' => ['Colour' => $colour, 'Size' => $size], 'price' => $price, 'stock' => 3,
        ];
        $saved = $this->postJson(self::URL, [
            'variant_mode' => 'combination', 'variant_options' => ['Colour', 'Size'], 'track_stock' => true,
            'variants' => [$row('Red', '10x20x100', '£100'), $row('Red', '10x20x150', '£110')],
        ] + $this->product())->assertCreated()->json();
        $url = self::URL.'/'.$saved['id'];
        [$first, $second] = $saved['variants'];
        $saved['variants'] = [$row('Blue', '10x20x100', '£120'), $first, $row('Blue', '10x20x150', '£190'), $second];
        $saved['channel_changes'] = [
            ['variant_index' => 2, 'channel' => 'amazon-uk', 'selected' => true, 'price_override_pence' => 19500],
            ['item_id' => $first['item_id'], 'channel' => 'google-shopping', 'selected' => true],
            ['variant_index' => 0, 'channel' => 'amazon-uk', 'selected' => true, 'price_override_pence' => 12500],
            ['variant_index' => 0, 'channel' => 'ebay-uk', 'selected' => true, 'price_override_pence' => null],
        ];
        $saved['preparation_changes'] = [
            ['variant_index' => 0, 'amazon_allocated' => null, 'ebay_allocated' => 1, 'brand' => 'Sample'],
            ['variant_index' => 2, 'amazon_allocated' => 2, 'amazon_category' => '1350624031'],
        ];
        $this->putJson($url, $saved)->assertOk();
        $reopened = $this->getJson($url)->assertOk()->json();
        $this->assertCount(4, array_unique(array_column($reopened['variants'], 'sku')));
        $items = collect($reopened['channel_items'])->keyBy('item_id');
        $this->assertSame([12000, 10000, 19000, 11000], array_map(
            fn ($variant) => $items[$variant['item_id']]['website_price_pence'], $reopened['variants']
        ));
        $small = $items[$reopened['variants'][0]['item_id']];
        $large = $items[$reopened['variants'][2]['item_id']];
        $this->assertSame(['amazon' => null, 'ebay' => 1], $small['stock_limits']);
        $this->assertSame(2, $large['stock_limits']['amazon']);
        $this->assertSame('Sample', $small['preparation']['brand']);
        $this->assertSame('1350624031', $large['preparation']['amazon_category']);
        $this->assertEquals(['amazon-uk' => 12500, 'ebay-uk' => null], array_column($small['drafts'], 'price_override_pence', 'channel'));
        $this->assertSame(['amazon-uk' => 19500], array_column($large['drafts'], 'price_override_pence', 'channel'));
        $this->assertSame(['google-shopping'], array_column($items[$first['item_id']]['drafts'], 'channel'));
        $this->assertSame([], $items[$second['item_id']]['drafts']);
        $this->putJson($url, $saved)->assertConflict();
        Http::assertNothingSent();
    }

    public function test_indexed_changes_reject_ambiguous_targets_and_cannot_replace_an_existing_item(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $saved = $this->postJson(self::URL, $this->product())->assertCreated()->json();
        $url = self::URL.'/'.$saved['id'];
        $saved['variants'][] = ['option' => 'Size', 'value' => '500 mm'];
        $offer = ['channel' => 'amazon-uk', 'selected' => true];
        $target = ['variant_index' => 2];
        foreach ([
            [], ['variant_index' => -1], ['variant_index' => 3], ['variant_index' => '2'], ['variant_index' => 0],
            $target + ['item_id' => $saved['variants'][0]['item_id']], $target + ['item_id' => null],
        ] as $invalid) {
            $this->putJson($url, $saved + ['channel_changes' => [$invalid + $offer]])->assertUnprocessable();
            $this->putJson($url, $saved + ['preparation_changes' => [$invalid + ['brand' => 'Wrong']]])->assertUnprocessable();
        }
        $saved['channel_changes'] = [$target + $offer];
        $this->putJson($url, ['price_on_request' => true] + $saved)->assertUnprocessable();
        $this->putJson($url, $saved + ['preparation_changes' => [$target, $target]])->assertUnprocessable();
        $this->putJson($url, $saved + ['preparation_changes' => [$target + ['amazon_allocated' => 1]]])->assertUnprocessable();
        $missing = $saved;
        unset($missing['inventory_version']);
        $this->putJson($url, $missing)->assertUnprocessable();
        $missing = $saved;
        unset($missing['variants'][0]['item_id']);
        $missing['channel_changes'][0]['variant_index'] = 0;
        $this->putJson($url, $missing)->assertUnprocessable();
        array_unshift($saved['variants'], ['option' => 'Size', 'value' => '']);
        $this->putJson($url, $saved)->assertUnprocessable();
        $this->assertDatabaseCount('catalog_items', 2);
        $this->assertDatabaseEmpty('channel_listings');
        $this->assertDatabaseEmpty('channel_item_profiles');
        $this->getJson($url)->assertOk()->assertJsonPath('inventory_version', $saved['inventory_version']);
    }

    public function test_invalid_initial_drafts_leave_no_product_stock_or_drafts_behind(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $amazon = ['channel' => 'amazon-uk'];
        foreach ([
            [$amazon, ['channel' => 'google-ads', 'price_override_pence' => 199]],
            [['channel' => 'google-shopping', 'price_override_pence' => 100]],
            [$amazon, $amazon], [['channel' => 'other']], ['amazon-uk'], $amazon,
            [$amazon + ['item_id' => (string) Str::uuid()]], [$amazon + ['price_override_pence' => 0]],
            [$amazon + ['price_override_pence' => true]], [$amazon + ['price_override_pence' => 1.5]],
            [$amazon + ['selected' => false]], [$amazon + ['status' => 'live']],
            [['channel' => 'google-ads', 'budget_pence' => 123]],
        ] as $invalid) {
            $this->postJson(self::URL, $this->product() + ['initial_channels' => $invalid])->assertUnprocessable();
        }
        $valid = $this->product() + ['initial_channels' => [$amazon]];
        $this->postJson(self::URL, $valid + ['price_on_request' => true])->assertUnprocessable();
        $this->postJson(self::URL, $valid + ['item_id' => (string) Str::uuid()])->assertUnprocessable();
        $valid['variants'][] = ['option' => 'Size', 'value' => ''];
        $this->postJson(self::URL, $valid)->assertUnprocessable();
        foreach (['products', 'catalog_items', 'inventory_skus', 'inventory_movements', 'channel_listings', 'channel_events'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_no_selected_destinations_retains_the_normal_creation_flow(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson(self::URL, $this->product() + ['initial_channels' => []])
            ->assertCreated()->assertJsonPath('channel_items.0.drafts', []);
        $this->assertDatabaseCount('channel_listings', 0);
        $this->assertDatabaseCount('channel_events', 0);
    }
}
