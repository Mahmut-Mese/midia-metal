<?php

namespace Tests\Feature;

use App\Channels\EbayOAuth;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EbayCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/admin/sales-channels/ebay-uk/categories';

    private const TOKEN = 'https://api.sandbox.ebay.com/identity/v1/oauth2/token';

    private const ROOT = 'https://api.sandbox.ebay.com/commerce/taxonomy/v1/get_default_category_tree_id?marketplace_id=EBAY_GB';

    private const TREE = 'https://api.sandbox.ebay.com/commerce/taxonomy/v1/category_tree/3';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app['env'] = 'qa';
        config([
            'marketplaces.ebay_environment' => 'sandbox',
            'marketplaces.catalogue.ebay-uk.read' => true,
            'marketplaces.ebay-uk' => ['client_id' => 'app', 'client_secret' => 'private-cert'],
        ]);
    }

    private function signIn(): void
    {
        $this->actingAs(AdminUser::factory()->create(['job_role' => AdminUser::ADMIN]), 'sanctum');
    }

    private function tree(string $version = '125', string $id = '53297'): array
    {
        return ['categoryTreeId' => '3', 'categoryTreeVersion' => $version, 'applicableMarketplaceIds' => [],
            'rootCategoryNode' => ['childCategoryTreeNodes' => [[
                'category' => ['categoryName' => 'Industrial', 'categoryId' => '1'],
                'childCategoryTreeNodes' => [[
                    'category' => ['categoryName' => 'Fans', 'categoryId' => $id],
                    'leafCategoryTreeNode' => true, 'parentCategoryTreeNodeHref' => 'provider-only',
                ]],
            ]]],
        ];
    }

    public function test_only_authorised_staff_can_request_the_tree(): void
    {
        url()->forceScheme('https');
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $admin = AdminUser::factory()->create();
        $admin->job_role = null;
        $this->actingAs($admin, 'sanctum');
        $this->getJson(self::ENDPOINT)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_admin_gets_only_category_names_and_leaf_ids_and_can_reuse_the_tree(): void
    {
        $this->signIn();
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'test-grant']),
            self::ROOT => Http::response(['categoryTreeId' => '3', 'categoryTreeVersion' => '125']),
            self::TREE => Http::response($this->tree()),
        ]);
        $expected = ['categories' => [['name' => 'Industrial', 'children' => [['id' => '53297', 'name' => 'Fans']]]], 'stale' => false];
        $this->getJson(self::ENDPOINT)->assertOk()->assertExactJson($expected);
        $this->getJson(self::ENDPOINT)->assertOk()->assertExactJson($expected);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN && $request->data() === [
            'grant_type' => 'client_credentials', 'scope' => EbayOAuth::SCOPE,
        ]);
        Http::assertSent(fn (Request $request) => $request->url() === self::TREE
            && $request->hasHeader('Authorization', 'Bearer test-grant'));

        $this->travel(25)->hours();
        $this->getJson(self::ENDPOINT)->assertOk()->assertExactJson($expected);
        Http::assertSentCount(5);
        config(['marketplaces.ebay_environment' => 'production']);
        $this->getJson(self::ENDPOINT)->assertStatus(503);
        config(['marketplaces.ebay_environment' => 'sandbox', 'marketplaces.catalogue.ebay-uk.read' => false]);
        $this->getJson(self::ENDPOINT)->assertStatus(503);
        Http::assertSentCount(5);
    }

    public function test_invalid_refresh_keeps_last_good_categories_and_new_version_replaces_them(): void
    {
        $this->signIn();
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'test-grant']),
            self::ROOT => Http::sequence()->push(['categoryTreeId' => '3', 'categoryTreeVersion' => '125'])
                ->push(['categoryTreeId' => '3', 'categoryTreeVersion' => '126'])
                ->push(['categoryTreeId' => '3', 'categoryTreeVersion' => '126']),
            self::TREE => Http::sequence()->push($this->tree())->push($this->tree('126', 'bad-id'))->push($this->tree('126', '123')),
        ]);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('stale', false);
        $this->travel(25)->hours();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('stale', true)->assertJsonPath('categories.0.children.0.id', '53297');
        $this->travel(2)->minutes();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('stale', false)->assertJsonPath('categories.0.children.0.id', '123');
        Http::assertSentCount(9);
    }

    public function test_failed_first_request_is_rate_limited_and_does_not_return_provider_details(): void
    {
        $this->signIn();
        Http::fake([self::TOKEN => Http::response(['error' => 'provider-secret'], 403)]);
        $this->getJson(self::ENDPOINT)->assertStatus(503)->assertDontSee('provider-secret');
        $this->getJson(self::ENDPOINT)->assertStatus(503);
        Http::assertSentCount(1);
    }
}
