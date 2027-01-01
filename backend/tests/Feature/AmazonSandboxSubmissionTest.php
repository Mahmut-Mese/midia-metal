<?php

namespace Tests\Feature;

use App\Channels\AmazonSandbox;
use App\Channels\ChannelApproval;
use App\Channels\ChannelConnections;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AmazonSandboxSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTS = '/api/admin/products';

    private const MATCHES = '/api/admin/product-listing-matches?';

    private const AMAZON = '/api/admin/sales-channels/amazon-uk';

    private const TOKEN = 'https://api.amazon.com/auth/o2/token';

    private const LISTINGS = 'https://sandbox.sellingpartnerapi-eu.amazon.com/listings/2021-08-01/items/AXXXXXXXXXXXX/';

    private const ACK = [
        'sku' => 'GM-ZDPI-9B4E', 'status' => 'ACCEPTED',
        'submissionId' => 'f1dc2914-75dd-11ea-bc55-0242ac130003', 'issues' => [],
    ];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->directory = sys_get_temp_dir().'/amazon-submit-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        $this->app->useStoragePath($this->directory);
        $this->app['env'] = 'qa';
        config([
            'app.url' => 'https://test.midiametal.com', 'app.debug' => false,
            'marketplaces.amazon-uk' => ['enabled' => false], 'order_sync.amazon-uk' => false,
            'marketplaces.catalogue.amazon-uk' => ['read' => false, 'write' => false],
        ]);
        $file = storage_path('amazon-sandbox.enc');
        file_put_contents($file, Crypt::encryptString(json_encode([
            'client_id' => 'private-client', 'client_secret' => 'private-secret', 'refresh_token' => 'private-refresh',
        ])));
        chmod($file, 0600);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function product(): array
    {
        $parcel = ['shipping_weight_kg' => 2, 'shipping_length_cm' => 50, 'shipping_width_cm' => 50, 'shipping_height_cm' => 5];

        return [
            'name' => 'Baffle filter', 'product_code' => 'BF', 'description' => 'Washable filter.',
            'image' => '/uploads/filter.jpg', 'price' => '£16.00', 'active' => true, 'track_stock' => true,
            'variants' => [
                ['option' => 'Size', 'value' => '495 mm', 'price' => '£17.50', 'stock' => 8] + $parcel,
                ['option' => 'Size', 'value' => '445 mm', 'price' => '£16.00', 'stock' => 5] + $parcel,
            ],
        ];
    }

    private function prepared(?int $override = null): array
    {
        $product = $this->postJson(self::PRODUCTS, $this->product())->assertCreated()->json();
        $id = $product['variants'][0]['item_id'];
        $product['channel_changes'] = [[
            'item_id' => $id, 'channel' => 'amazon-uk', 'selected' => true, 'price_override_pence' => $override,
        ]];
        $product['preparation_changes'] = [[
            'item_id' => $id, 'brand' => 'Example', 'manufacturer' => 'Example Works', 'gtin' => '036000291452',
            'amazon_category' => 'Filters', 'amazon_match' => 'new', 'amazon_allocated' => 3,
        ]];

        return $product;
    }

    public function test_explicit_create_publishes_the_website_and_reports_incomplete_new_sizes(): void
    {
        Http::fake();
        $response = $this->postJson(self::PRODUCTS, [
            'publication_action' => 'publish', 'initial_channels' => [['channel' => 'amazon-uk']],
        ] + $this->product())->assertCreated()->assertJsonPath('publication.website', true)
            ->assertJsonCount(2, 'publication.amazon');
        $this->assertDatabaseHas('products', ['id' => $response->json('id'), 'active' => true]);
        foreach ($response->json('publication.amazon') as $row) {
            $this->assertSame('blocked', $row['status']);
            $this->assertContains('Choose a marketplace category.', $row['issues']);
        }
        Http::assertNothingSent();
    }

    public function test_new_draft_stays_inactive_until_published_with_its_token(): void
    {
        Http::fake();
        $response = $this->postJson(self::PRODUCTS, [
            'publication_action' => 'draft', 'initial_channels' => [['channel' => 'amazon-uk']],
        ] + $this->product())->assertCreated()->assertJsonPath('active', false);
        $product = $response->json();
        $this->assertDatabaseHas('products', ['id' => $product['id'], 'active' => false]);
        $this->assertDatabaseCount('channel_listings', 2);
        $this->assertSame($product['inventory_version'], $product['edit_draft']['inventory_version']);
        $this->putJson(self::PRODUCTS.'/'.$product['id'], [
            'active' => true, 'publication_action' => 'publish', 'draft_token' => $product['edit_draft']['token'],
        ] + $product)->assertOk()->assertJsonPath('publication.website', true)->assertJsonPath('active', true);
        $this->assertDatabaseEmpty('product_edit_drafts');
        Http::assertNothingSent();
    }

    public function test_existing_product_edits_are_private_and_stock_is_unchanged_until_publish(): void
    {
        Http::fake();
        $saved = $this->postJson(self::PRODUCTS, $this->product())->assertCreated()->json();
        $url = self::PRODUCTS.'/'.$saved['id'];
        $public = '/api/v1/products/'.$saved['id'];
        $change = ['name' => 'Revised filter', 'publication_action' => 'draft'] + $saved;
        $change['variants'][0]['stock'] = 4;
        $change['variants'][0]['dimension_unit'] = 'mm';
        $change['variants'][0]['size_group'] = 'size-1';
        $change['variant_table_columns']['pending_attributes'] = ['Texture'];
        $token = $this->putJson($url, $change)->assertOk()->assertJsonPath('active', true)
            ->assertJsonPath('inventory_version', $saved['inventory_version'])->json('edit_draft.token');
        $this->getJson($public)->assertOk()->assertJsonPath('name', 'Baffle filter')->assertJsonPath('variants.0.stock', 8)
            ->assertJsonMissingPath('edit_draft')->assertDontSee($token);
        $draft = $this->getJson($url)->assertOk()->assertJsonPath('edit_draft.fields.name', 'Revised filter')
            ->assertJsonPath('edit_draft.fields.variants.0.dimension_unit', 'mm')
            ->assertJsonPath('edit_draft.fields.variants.0.size_group', 'size-1')
            ->assertJsonPath('edit_draft.fields.variant_table_columns.pending_attributes', ['Texture'])
            ->assertJsonPath('edit_draft.token', $token)->json('edit_draft');
        $this->putJson($url, ['publication_action' => 'publish', 'draft_token' => $token] + $draft['fields'])
            ->assertJsonPath('variants.0.dimension_unit', 'mm')
            ->assertJsonPath('variants.0.size_group', 'size-1')
            ->assertJsonPath('variant_table_columns.pending_attributes', ['Texture'])
            ->assertOk()->assertJsonPath('publication.website', true)->assertJsonPath('publication.amazon', []);
        $this->getJson($public)->assertOk()->assertJsonPath('name', 'Revised filter')->assertJsonPath('variants.0.stock', 4);
        $this->assertDatabaseEmpty('product_edit_drafts');
        Http::assertNothingSent();
    }

    public function test_new_size_offers_stay_private_until_publish_and_use_the_new_sku(): void
    {
        Http::fake();
        $saved = $this->postJson(self::PRODUCTS, $this->product())->assertCreated()->json();
        $url = self::PRODUCTS.'/'.$saved['id'];
        $saved['variants'][] = ['option' => 'Size', 'value' => '545 mm', 'price' => '£25.00', 'stock' => 4];
        $saved['channel_changes'] = [[
            'variant_index' => 2, 'channel' => 'amazon-uk', 'selected' => true, 'price_override_pence' => 2700,
        ]];
        $saved['preparation_changes'] = [['variant_index' => 2, 'brand' => 'Example', 'amazon_allocated' => 2]];
        $saved['publication_action'] = 'draft';
        $this->putJson($url, ['variants' => [...$saved['variants'], []]] + $saved)->assertUnprocessable();
        $this->assertDatabaseEmpty('product_edit_drafts');
        $this->putJson($url, $saved)->assertOk()->assertJsonCount(2, 'variants');
        $draft = $this->getJson($url)->assertOk()->json('edit_draft');
        $this->assertEquals($saved['channel_changes'], $draft['fields']['channel_changes']);
        $this->assertEquals($saved['preparation_changes'], $draft['fields']['preparation_changes']);
        $this->assertDatabaseCount('catalog_items', 2);
        $this->assertDatabaseEmpty('channel_listings');

        $published = $this->putJson($url, ['publication_action' => 'publish', 'draft_token' => $draft['token']] + $draft['fields'])
            ->assertOk()->assertJsonPath('publication.website', true)->assertJsonCount(1, 'publication.amazon')
            ->assertJsonPath('publication.amazon.0.status', 'blocked')->json();
        $new = $published['variants'][2];
        $this->assertSame($new['sku'], $published['publication']['amazon'][0]['sku']);
        $this->assertDatabaseHas('channel_listings', [
            'item_id' => $new['item_id'], 'channel' => 'amazon-uk', 'planned_units' => 2, 'price_override_pence' => 2700,
        ]);
        $this->assertDatabaseHas('catalog_items', ['id' => $new['item_id'], 'on_hand' => 4, 'amazon_allocated' => 0]);
        $this->assertDatabaseHas('channel_item_profiles', ['item_id' => $new['item_id'], 'brand' => 'Example', 'amazon_match' => 'unreviewed']);
        $this->assertDatabaseEmpty('product_edit_drafts');
        Http::assertNothingSent();
    }

    private function unpublishedOffers(): array
    {
        $fields = $this->product();
        $fields['variant_mode'] = 'combination';
        $fields['variant_options'] = ['Size', 'Finish'];
        foreach ($fields['variants'] as $index => &$row) {
            $row['attributes'] = ['Size' => $row['value'], 'Finish' => $index === 0 ? 'Red' : 'Blue'];
            unset($row['option'], $row['value']);
        }
        unset($row);
        $fields['channel_changes'] = [
            ['variant_index' => 1, 'channel' => 'amazon-uk', 'selected' => true, 'price_override_pence' => 2199],
            ['variant_index' => 0, 'channel' => 'google-shopping', 'selected' => true],
        ];
        $fields['preparation_changes'] = [[
            'variant_index' => 1, 'brand' => 'Example', 'manufacturer' => 'Example Works', 'gtin' => '036000291452',
            'amazon_category' => '1350624031', 'amazon_match' => 'new', 'amazon_allocated' => 3,
        ]];

        return $fields;
    }

    public function test_draft_matches_use_the_future_sku_and_barcode_without_enrolling_or_contacting_a_marketplace(): void
    {
        Http::fake();
        $this->actingAs(AdminUser::factory()->create(['job_role' => AdminUser::ADMIN]), 'sanctum');
        $gtin = '036000291452';
        DB::table('channel_candidate_offers')->insert([
            ['channel' => 'amazon-uk', 'listing_id' => 'A1', 'title' => 'Filter', 'sku' => 'BF-RED-495-MM', 'gtin' => $gtin],
            ['channel' => 'ebay-uk', 'listing_id' => 'E2', 'title' => 'Another filter', 'sku' => 'OTHER', 'gtin' => $gtin],
            ['channel' => 'amazon-uk', 'listing_id' => 'A3', 'title' => 'Single size', 'sku' => 'BF', 'gtin' => null],
        ]);
        $product = $this->unpublishedOffers();
        $query = ['code' => 'bf', 'selection' => json_encode($product['variants'][0]['attributes']), 'multiple' => 1];
        $response = $this->getJson(self::MATCHES.http_build_query($query + ['gtin' => $gtin]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'matches.amazon-uk')->assertJsonPath('matches.amazon-uk.0.listing_id', 'A1')
            ->assertJsonPath('matches.ebay-uk.0.listing_id', 'E2')->assertJsonPath('matches.ebay-uk.0.sku_mismatch', true)
            ->assertJsonPath('matches.ebay-uk.0.conflict', true)->assertDontSee($gtin);
        $this->getJson(self::MATCHES.http_build_query($query + ['gtin' => '0360']))->assertOk()
            ->assertJsonMissingPath('matches.amazon-uk.0.conflict')->assertJsonCount(0, 'matches.ebay-uk');
        $this->getJson(self::MATCHES.http_build_query(['multiple' => 0] + $query))->assertOk()
            ->assertJsonPath('sku', 'BF')->assertJsonPath('matches.amazon-uk.0.listing_id', 'A3');
        $this->assertDatabaseEmpty('products');
        $this->assertDatabaseEmpty('catalog_items');
        $this->assertDatabaseEmpty('inventory_skus');
        $this->assertDatabaseEmpty('product_edit_drafts');
        $this->assertDatabaseEmpty('channel_listings');

        unset($product['channel_changes'], $product['preparation_changes']);
        $this->postJson(self::PRODUCTS, ['publication_action' => 'draft'] + $product)
            ->assertCreated()->assertJsonPath('variants.0.sku', $response->json('sku'));
        Http::assertNothingSent();
    }

    public function test_draft_lookup_accepts_only_complete_options_and_is_unavailable_outside_qa(): void
    {
        Http::fake();
        $query = ['code' => 'BF', 'selection' => '{}', 'multiple' => 0];
        foreach ([['code' => '??'], ['multiple' => 1], ['selection' => '[]'], ['selection' => '{'],
            ['selection' => '{"Size":" "}'], ['selection' => '{"Size":["a"]}']] as $invalid) {
            $this->getJson(self::MATCHES.http_build_query($invalid + $query))->assertUnprocessable();
        }
        $this->actingAs(AdminUser::factory()->create(['job_role' => null]), 'sanctum');
        $this->getJson(self::MATCHES.http_build_query($query))->assertForbidden();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->app['env'] = 'testing';
        $this->getJson(self::MATCHES.http_build_query($query))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_corrected_draft_without_skus_can_prepare_offers_and_only_publish_submits_them(): void
    {
        Http::fake([self::TOKEN => Http::response(['access_token' => 'private-token']), self::LISTINGS.'*' => Http::response(self::ACK)]);
        $product = Product::factory()->combination([], [
            ['attributes' => [], 'price' => '£16.00'], ['attributes' => [], 'price' => '£16.00'],
        ])->create(['product_code' => 'BF']);
        $url = self::PRODUCTS.'/'.$product->id;
        $this->getJson($url)->assertOk()->assertJsonPath('publication_enabled', true)
            ->assertJsonPath('inventory_version', 0)->assertJsonStructure(['inventory_review']);
        $change = ['publication_action' => 'draft', 'inventory_version' => 0] + $this->unpublishedOffers();
        // Start with a corrected, untracked private draft, as in the existing editor.
        $firstDraft = $this->putJson($url, [
            'track_stock' => false, 'variants' => [['stock' => null] + $change['variants'][0]],
            'channel_changes' => [['variant_index' => 0, 'channel' => 'ebay-uk', 'selected' => true]],
            'preparation_changes' => [['variant_index' => 0, 'ebay_category' => '123456', 'ebay_match' => 'new']],
        ] + $change)->assertOk()->assertJsonPath('edit_draft.fields.channel_changes.0.channel', 'ebay-uk')
            ->assertJsonPath('edit_draft.fields.preparation_changes.0.ebay_category', '123456')->json('edit_draft');
        $change['draft_token'] = $firstDraft['token'];
        $this->putJson($url, $change)->assertOk()->assertJsonPath('inventory_version', 0)
            ->assertJsonMissingPath('publication')->assertJsonCount(0, 'channel_items');
        $draft = $this->getJson($url)->assertOk()->json('edit_draft');
        $this->assertEquals($change['channel_changes'], $draft['fields']['channel_changes']);
        $this->assertEquals($change['preparation_changes'], $draft['fields']['preparation_changes']);
        $this->getJson('/api/v1/products/'.$product->id)->assertOk()->assertJsonPath('name', $product->name)
            ->assertJsonPath('variants.0.attributes', [])->assertJsonMissingPath('edit_draft');
        $this->assertDatabaseEmpty('catalog_items');
        $this->assertDatabaseEmpty('channel_listings');
        $this->assertDatabaseEmpty('channel_item_profiles');
        Http::assertNothingSent();

        $published = $this->putJson($url, ['publication_action' => 'publish', 'draft_token' => $draft['token']] + $draft['fields'])
            ->assertOk()->assertJsonPath('publication.website', true)->assertJsonCount(1, 'publication.amazon')
            ->assertJsonPath('publication.amazon.0.status', 'accepted')->assertJsonMissingPath('inventory_review')->json();
        [$first, $second] = $published['variants'];
        $this->assertSame($second['sku'], $published['publication']['amazon'][0]['sku']);
        $this->assertDatabaseCount('channel_listings', 2);
        $this->assertDatabaseHas('channel_listings', ['item_id' => $first['item_id'], 'channel' => 'google-shopping']);
        $this->assertDatabaseHas('channel_listings', [
            'item_id' => $second['item_id'], 'channel' => 'amazon-uk', 'price_override_pence' => 2199, 'planned_units' => 3,
        ]);
        $this->assertDatabaseHas('channel_item_profiles', [
            'item_id' => $second['item_id'], 'brand' => 'Example', 'amazon_category' => '1350624031', 'amazon_match' => 'new',
        ]);
        $this->assertDatabaseEmpty('product_edit_drafts');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === self::LISTINGS.rawurlencode($second['sku']).'?marketplaceIds=A1F83G8C2ARO7P'
            && $request['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax'] === 21.99);
    }

    public function test_first_hidden_draft_keeps_per_variant_settings_without_activating_listings(): void
    {
        Http::fake();
        $saved = $this->postJson(self::PRODUCTS, ['publication_action' => 'draft'] + $this->unpublishedOffers())
            ->assertCreated()->assertJsonPath('active', false)->assertJsonMissingPath('publication')->json();
        $reopened = $this->getJson(self::PRODUCTS.'/'.$saved['id'])->assertOk()->json();
        $items = collect($reopened['channel_items'])->keyBy('item_id');
        [$first, $second] = $reopened['variants'];
        $this->assertSame(['google-shopping'], array_column($items[$first['item_id']]['drafts'], 'channel'));
        $this->assertSame(['amazon-uk' => 2199], array_column($items[$second['item_id']]['drafts'], 'price_override_pence', 'channel'));
        $this->assertSame('Example', $items[$second['item_id']]['preparation']['brand']);
        $this->assertSame(3, $items[$second['item_id']]['stock_limits']['amazon']);
        $this->assertFalse(DB::table('channel_listings')->whereNotNull('approved_at')->exists());
        $this->assertDatabaseMissing('channel_events', ['action' => 'sandbox_accepted']);
        Http::assertNothingSent();
    }

    public function test_deactivating_an_untracked_product_preserves_its_first_offers_without_submitting_them(): void
    {
        Http::fake();
        $product = Product::factory()->create(['product_code' => 'BF']);
        $saved = $this->putJson(self::PRODUCTS.'/'.$product->id, [
            'publication_action' => 'deactivate', 'active' => false, 'inventory_version' => 0, 'track_stock' => false,
            'preparation_changes' => [[
                'variant_index' => 1, 'brand' => 'Example', 'amazon_match' => 'unreviewed', 'amazon_allocated' => null,
            ]],
        ] + $this->unpublishedOffers())->assertOk()->assertJsonPath('active', false)->assertJsonMissingPath('publication')->json();
        $id = $saved['variants'][1]['item_id'];
        $this->assertDatabaseHas('catalog_items', ['id' => $id, 'on_hand' => null]);
        $this->assertDatabaseHas('channel_listings', [
            'item_id' => $id, 'channel' => 'amazon-uk', 'price_override_pence' => 2199, 'approved_at' => null,
        ]);
        $this->assertDatabaseHas('channel_item_profiles', ['item_id' => $id, 'brand' => 'Example', 'amazon_match' => 'unreviewed']);
        $this->assertDatabaseEmpty('stock_sync_events');
        Http::assertNothingSent();
    }

    public function test_hidden_product_with_a_previously_approved_listing_keeps_its_stock_until_publish(): void
    {
        Http::fake();
        $saved = $this->postJson(self::PRODUCTS, ['publication_action' => 'draft'] + $this->unpublishedOffers())
            ->assertCreated()->assertJsonPath('active', false)->json();
        $id = $saved['variants'][1]['item_id'];
        DB::table('channel_listings')->where('item_id', $id)->update([
            'approved_at' => now(), 'approved_account' => ChannelApproval::account('amazon-uk'),
            'remote_listing_id' => 'A1', 'shared_stock' => true, 'sync_state' => 'synced',
        ]);
        $saved['variants'][1]['stock'] = 2;
        $this->putJson(self::PRODUCTS.'/'.$saved['id'], [
            'name' => 'Draft name', 'publication_action' => 'draft', 'draft_token' => $saved['edit_draft']['token'],
        ] + $saved)->assertOk()->assertJsonPath('inventory_version', $saved['inventory_version'])
            ->assertJsonPath('edit_draft.fields.variants.1.stock', 2)->assertJsonPath('variants.1.stock', 5);
        $this->assertDatabaseHas('products', ['id' => $saved['id'], 'active' => false, 'name' => $saved['name']]);
        $this->assertDatabaseHas('catalog_items', ['id' => $id, 'on_hand' => 5]);
        $this->assertDatabaseEmpty('stock_sync_events');
        Http::assertNothingSent();
    }

    public function test_invalid_offer_targets_or_stale_versions_cannot_be_saved_in_a_private_draft(): void
    {
        Http::fake();
        $product = Product::factory()->create(['product_code' => 'BF']);
        $url = self::PRODUCTS.'/'.$product->id;
        $fields = ['publication_action' => 'draft', 'inventory_version' => 0] + $this->unpublishedOffers();
        $offer = $fields['channel_changes'][0];
        $new = ['product_code' => 'NEW'] + $this->unpublishedOffers();
        $this->postJson(self::PRODUCTS, $new)->assertUnprocessable();
        array_unshift($new['variants'], []);
        $this->postJson(self::PRODUCTS, ['publication_action' => 'draft'] + $new)->assertUnprocessable();
        $this->putJson($url, ['inventory_version' => 1] + $fields)->assertConflict();
        $this->putJson($url, ['inventory_version' => null] + $fields)->assertUnprocessable();
        $this->putJson($url, ['channel_changes' => [$offer, $offer]] + $fields)->assertUnprocessable();
        $this->putJson($url, ['channel_changes' => [['channel' => 'google-shopping'] + $offer]] + $fields)->assertUnprocessable();
        foreach (['channel_changes', 'preparation_changes'] as $key) {
            $invalid = $fields;
            $invalid[$key][0]['variant_index'] = 2;
            $this->putJson($url, $invalid)->assertUnprocessable();
            unset($invalid[$key][0]['variant_index']);
            $invalid[$key][0]['item_id'] = (string) Str::uuid();
            $this->putJson($url, $invalid)->assertUnprocessable();
        }
        $this->assertDatabaseEmpty('product_edit_drafts');
        $this->assertDatabaseEmpty('catalog_items');
        $this->assertDatabaseEmpty('channel_listings');

        $enrolled = $this->postJson(self::PRODUCTS, ['product_code' => 'OTHER'] + $this->product())->assertCreated()->json();
        $enrolled['publication_action'] = 'draft';
        $enrolled['channel_changes'] = [$offer];
        $this->putJson(self::PRODUCTS.'/'.$enrolled['id'], $enrolled)->assertUnprocessable();
        unset($enrolled['variants'][1]['item_id'], $enrolled['variants'][1]['sku']);
        $this->putJson(self::PRODUCTS.'/'.$enrolled['id'], $enrolled)->assertUnprocessable();
        $this->assertDatabaseEmpty('product_edit_drafts');
        Http::assertNothingSent();
    }

    public function test_stale_edits_cannot_overwrite_publish_or_discard_a_newer_draft(): void
    {
        Http::fake();
        $saved = $this->postJson(self::PRODUCTS, $this->product())->assertCreated()->json();
        $url = self::PRODUCTS.'/'.$saved['id'];
        $change = ['name' => 'First edit', 'publication_action' => 'draft'] + $saved;
        $first = $this->putJson($url, $change)->assertOk()->json('edit_draft.token');
        $change['draft_token'] = $first;
        $latest = $this->putJson($url, ['name' => 'New edit'] + $change)->assertOk()->json('edit_draft.token');
        $this->assertNotSame($first, $latest);
        $this->putJson($url, $change)->assertConflict();
        $this->putJson($url, ['publication_action' => 'publish'] + $change)->assertConflict();
        $this->deleteJson($url.'/edit-draft', ['draft_token' => $first])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('edit_draft.fields.name', 'New edit');
        $this->deleteJson($url.'/edit-draft', ['draft_token' => $latest])->assertSuccessful();
        $this->assertDatabaseEmpty('product_edit_drafts');
        $this->assertDatabaseHas('products', ['id' => $saved['id'], 'name' => 'Baffle filter', 'active' => true]);
        Http::assertNothingSent();
    }

    #[TestWith([null, 17.50])]
    #[TestWith([2199, 21.99])]
    public function test_publish_submits_only_the_selected_size_after_saving(?int $override, float $price): void
    {
        $product = $this->prepared($override);
        $variant = $product['variants'][0];
        $target = self::LISTINGS.rawurlencode($variant['sku']).'?marketplaceIds=A1F83G8C2ARO7P';
        $levels = [];
        $before = DB::transactionLevel();
        Http::fake(function ($request) use (&$levels, $target) {
            $levels[] = DB::transactionLevel();

            return match ($request->url()) {
                self::TOKEN => Http::response(['access_token' => 'private-token']),
                $target => Http::response(self::ACK),
                default => Http::response([], 400),
            };
        });
        $this->putJson(self::PRODUCTS.'/'.$product['id'], ['publication_action' => 'publish'] + $product)
            ->assertOk()->assertJsonPath('publication.website', true)->assertDontSee('private-')
            ->assertJsonCount(1, 'publication.amazon')->assertJsonPath('publication.amazon.0.sku', $variant['sku'])
            ->assertJsonPath('publication.amazon.0.status', 'accepted')->assertJsonPath('publication.amazon.0.issues', []);
        $this->assertSame([$before, $before], $levels);
        Http::assertSentInOrder([
            fn ($r) => $r->method() === 'POST' && $r->url() === self::TOKEN && $r['refresh_token'] === 'private-refresh',
            fn ($r) => $r->method() === 'PUT' && $r->url() === $target && $r->hasHeader('x-amz-access-token', 'private-token')
                && ! array_key_exists('recommended_browse_nodes', $r['attributes'])
                && str_contains($r['attributes']['item_name'][0]['value'], 'Baffle filter')
                && str_contains($r['attributes']['item_name'][0]['value'], '495 mm')
                && $r['attributes']['fulfillment_availability'][0]['quantity'] === 3
                && $r['attributes']['purchasable_offer'][0]['currency'] === 'GBP'
                && $r['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax'] === $price,
        ]);
        $this->assertDatabaseHas('channel_listings', [
            'item_id' => $variant['item_id'], 'planned_units' => 3, 'approved_at' => null, 'remote_listing_id' => null,
        ]);
        $this->assertDatabaseHas('channel_events', ['item_id' => $variant['item_id'], 'action' => 'sandbox_accepted']);
        $this->assertDatabaseHas('catalog_items', ['id' => $variant['item_id'], 'amazon_allocated' => 0, 'on_hand' => 8]);
    }

    public function test_reopened_sizes_submit_their_own_saved_uk_browse_nodes(): void
    {
        Http::fake([self::TOKEN => Http::response(['access_token' => 'private-token']), self::LISTINGS.'*' => Http::response(self::ACK)]);
        $product = $this->prepared();
        $url = self::PRODUCTS.'/'.$product['id'];
        [$first, $second] = $product['variants'];
        $nodes = [$first['sku'] => '1350624031', $second['sku'] => '123456789012345'];
        $product['channel_changes'][] = ['item_id' => $second['item_id'], 'channel' => 'amazon-uk', 'selected' => true];
        $product['preparation_changes'][0]['amazon_category'] = $nodes[$first['sku']];
        $product['preparation_changes'][] = [
            'item_id' => $second['item_id'], 'gtin' => '4006381333931', 'amazon_category' => $nodes[$second['sku']],
        ] + $product['preparation_changes'][0];
        $this->putJson($url, $product)->assertOk();
        $saved = $this->getJson($url)->assertOk()->json();
        $this->assertEquals($nodes, collect($saved['channel_items'])->pluck('preparation.amazon_category', 'sku')->all());
        Http::assertNothingSent();

        $saved['variants'] = array_reverse($saved['variants']);
        $this->putJson($url, ['publication_action' => 'publish'] + $saved)->assertOk()
            ->assertJsonPath('publication.amazon.0.status', 'accepted')->assertJsonPath('publication.amazon.1.status', 'accepted');
        foreach ($nodes as $sku => $node) {
            Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r->url() === self::LISTINGS.rawurlencode($sku).'?marketplaceIds=A1F83G8C2ARO7P'
                && $r['productType'] === 'PRODUCT'
                && $r['attributes']['recommended_browse_nodes'] === [['marketplace_id' => 'A1F83G8C2ARO7P', 'value' => $node]]);
        }
        Http::assertSentCount(3);
    }

    public function test_missing_or_invalid_categories_are_never_coerced_to_browse_node_ids(): void
    {
        Http::fake([self::TOKEN => Http::response(['access_token' => 'private-token']), self::LISTINGS.'*' => Http::response(self::ACK)]);
        $items = [];
        foreach ([null, '0', '0123', '-5', '1234567890123456', '1e3', '123 Filters', 123] as $index => $category) {
            $items['item-'.$index] = array_filter([
                'sku' => 'TEST-'.$index, 'title' => 'Filter', 'price_pence' => 1000, 'quantity' => 1, 'category' => $category,
            ], fn ($value) => $value !== null);
        }
        app(AmazonSandbox::class)->submit($items);
        Http::assertSentCount(count($items) + 1);
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT' && array_key_exists('recommended_browse_nodes', $r['attributes']));
    }

    public function test_missing_category_blocks_amazon_but_saves_the_website_edit(): void
    {
        Http::fake();
        $product = $this->prepared();
        unset($product['preparation_changes'][0]['amazon_category']);
        $product['name'] = 'Website filter';
        $this->putJson(self::PRODUCTS.'/'.$product['id'], ['publication_action' => 'publish'] + $product)
            ->assertOk()->assertJsonPath('publication.website', true)->assertJsonPath('publication.amazon.0.status', 'blocked')
            ->assertJsonPath('publication.amazon.0.issues', ['Choose a marketplace category.']);
        $this->assertDatabaseHas('products', ['id' => $product['id'], 'name' => 'Website filter', 'active' => true]);
        Http::assertNothingSent();
    }

    public function test_publish_reports_each_size_and_channel_without_treating_sandbox_acceptance_as_live(): void
    {
        $product = $this->prepared();
        [$ready, $blocked] = $product['variants'];
        $target = self::LISTINGS.rawurlencode($ready['sku']).'?marketplaceIds=A1F83G8C2ARO7P';
        Http::fake([self::TOKEN => Http::response(['access_token' => 'private-token']), $target => Http::response(self::ACK)]);
        $product['channel_changes'][] = ['item_id' => $blocked['item_id'], 'channel' => 'amazon-uk', 'selected' => true];
        $product['channel_changes'][] = ['item_id' => $ready['item_id'], 'channel' => 'ebay-uk', 'selected' => true];
        $product['preparation_changes'][0] += ['ebay_category' => '12345', 'ebay_match' => 'new', 'ebay_allocated' => 2];
        $url = self::PRODUCTS.'/'.$product['id'];
        $saved = $this->putJson($url, ['publication_action' => 'publish'] + $product)->assertOk()
            ->assertJsonPath('active', true)->assertJsonPath('publication.website', true)
            ->assertJsonPath('publication.other.0.channel', 'ebay-uk')->assertJsonPath('publication.other.0.status', 'blocked')->json();
        $expected = [$ready['sku'] => 'accepted', $blocked['sku'] => 'blocked'];
        $this->assertEquals($expected, array_column($saved['publication']['amazon'], 'status', 'sku'));
        $items = $this->getJson(self::AMAZON)->assertOk()->assertJsonPath('live_count', 0)->assertJsonCount(2, 'items')->json('items');
        $this->assertEquals($expected, array_column($items, 'sandbox_status', 'sku'));
        foreach ($items as $item) {
            $this->assertFalse($item['approved']);
            $this->assertSame('Draft', $item['status']);
        }
        $this->putJson($url, ['name' => 'Updated filter'] + $saved)->assertOk();
        $this->getJson(self::AMAZON.'?search='.$ready['sku'])->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.sandbox_status', 'draft')->assertJsonPath('items.0.approved', false)->assertJsonPath('live_count', 0);
        Http::assertSentCount(2);
    }

    #[TestWith(['blocked'])]
    #[TestWith(['accepted'])]
    public function test_ebay_sandbox_approval_is_independent_of_amazon_and_preserves_its_outcome(string $status): void
    {
        config([
            'marketplaces.ebay_environment' => 'sandbox', 'marketplaces.checks_enabled' => true,
            'marketplaces.catalogue.ebay-uk' => ['read' => true, 'write' => true], 'order_sync.ebay-uk' => true,
            'marketplaces.ebay-uk' => ['client_id' => 'example', 'client_secret' => 'example', 'refresh_token' => 'example', 'seller' => 'SELLER'],
        ]);
        Http::fake([
            'https://api.sandbox.ebay.com/identity/v1/oauth2/token' => Http::response(['access_token' => 'example']),
            'https://apiz.sandbox.ebay.com/commerce/identity/v1/user' => Http::response(['userId' => 'SELLER', 'registrationMarketplaceId' => 'EBAY_GB']),
            'https://api.sandbox.ebay.com/sell/account/v1/fulfillment_policy*' => Http::response(['fulfillmentPolicies' => []]),
            self::TOKEN => Http::response(['access_token' => 'private-token']),
            self::LISTINGS.'*' => Http::response(self::ACK),
        ]);
        $this->assertSame('verified', app(ChannelConnections::class)->check('ebay-uk')['status']);
        $account = ['channel' => 'ebay-uk', 'account' => ChannelApproval::account('ebay-uk')];
        DB::table('seller_snapshots')->insert($account + ['checked_at' => now()]);
        DB::table('marketplace_order_syncs')->insert($account + [
            'stream' => 'orders', 'complete' => true, 'completed_through' => now()->subMinutes(3),
            'window_start' => now()->subDay(), 'window_end' => now(),
        ]);
        $product = $this->prepared();
        $id = $product['variants'][0]['item_id'];
        if ($status === 'blocked') {
            unset($product['preparation_changes'][0]['amazon_category']);
        }
        $product['channel_changes'][] = ['item_id' => $id, 'channel' => 'ebay-uk', 'selected' => true];
        $product['preparation_changes'][0] += ['ebay_category' => '12345', 'ebay_match' => 'new', 'ebay_allocated' => 2];
        $this->putJson(self::PRODUCTS.'/'.$product['id'], ['publication_action' => 'publish'] + $product)
            ->assertOk()->assertJsonPath('publication.amazon.0.status', $status)->assertJsonPath('publication.other.0.status', 'approved');
        $this->assertDatabaseHas('channel_listings', ['item_id' => $id, 'channel' => 'ebay-uk', 'sync_state' => 'ready']);
        $this->assertDatabaseHas('catalog_items', ['id' => $id, 'amazon_allocated' => 0, 'ebay_allocated' => 0]);
        $this->assertDatabaseHas('channel_listings', ['item_id' => $id, 'channel' => 'ebay-uk', 'shared_stock' => true, 'planned_units' => 2]);
        $this->getJson(self::AMAZON)->assertOk()->assertJsonPath('items.0.sandbox_status', $status);
        Http::assertSentCount($status === 'blocked' ? 3 : 5);
    }

    public function test_amazon_failure_is_private_and_does_not_undo_the_website_save(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-token']),
            self::LISTINGS.'*' => Http::response(['errors' => [['message' => 'private-provider-error']]], 403),
        ]);
        $product = $this->prepared();
        $product['name'] = 'Published filter';
        $this->putJson(self::PRODUCTS.'/'.$product['id'], ['publication_action' => 'publish'] + $product)
            ->assertOk()->assertJsonPath('publication.website', true)->assertJsonPath('publication.amazon.0.status', 'failed')
            ->assertDontSee('private-');
        $this->assertDatabaseHas('products', ['id' => $product['id'], 'name' => 'Published filter', 'active' => true]);
        $this->assertDatabaseHas('channel_events', ['item_id' => $product['variants'][0]['item_id'], 'action' => 'sandbox_failed']);
        $this->getJson(self::AMAZON)->assertOk()->assertJsonPath('items.0.sandbox_status', 'failed')->assertJsonPath('live_count', 0);
        Http::assertSentCount(2);
    }

    public function test_an_ordinary_save_with_a_ready_draft_never_submits(): void
    {
        Http::fake();
        $product = $this->prepared();
        $saved = $this->putJson(self::PRODUCTS.'/'.$product['id'], $product)->assertOk()->assertJsonMissingPath('publication');
        $item = collect($saved->json('channel_items'))->sole('item_id', $product['variants'][0]['item_id']);
        $this->assertSame([], $item['readiness']['amazon-uk']);
        $this->assertSame(1750, $item['website_price_pence']);
        Http::assertNothingSent();
    }

    public function test_explicit_publish_requires_an_active_product_an_inventory_version_and_qa(): void
    {
        Http::fake();
        $payload = ['publication_action' => 'publish'] + $this->product();
        $this->postJson(self::PRODUCTS, ['active' => false] + $payload)->assertUnprocessable();
        $product = $this->prepared();
        unset($product['inventory_version']);
        $this->putJson(self::PRODUCTS.'/'.$product['id'], ['publication_action' => 'publish'] + $product)->assertUnprocessable();
        $this->app['env'] = 'production';
        $this->postJson(self::PRODUCTS, $payload)->assertUnprocessable();
        Http::assertNothingSent();
    }
}
