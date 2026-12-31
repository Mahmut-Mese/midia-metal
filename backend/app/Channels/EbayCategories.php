<?php

namespace App\Channels;

use App\Channels\ListingResponse as Result;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** A UK category tree shared by editors. No product data or seller grant is sent to eBay. */
final class EbayCategories
{
    public function catalogue(): array
    {
        $settings = config('marketplaces.ebay-uk');
        Result::check(EbayEnvironment::allows('ebay-uk') && config('marketplaces.catalogue.ebay-uk.read') === true
            && filled($settings['client_id'] ?? null) && filled($settings['client_secret'] ?? null));

        $key = 'ebay:categories:v1:EBAY_GB:'.config('marketplaces.ebay_environment');
        $saved = Cache::get($key);
        if ($saved && $saved['checked'] > now()->subDay()->timestamp) {
            return ['categories' => $saved['categories'], 'stale' => false];
        }

        // Limit refreshes during an outage. Keep the last good tree available for a week.
        if (Cache::add($key.':refresh', true, 60)) {
            try {
                $fresh = $this->refresh($settings, $saved);
                Cache::put($key, $fresh, now()->addWeek());

                return ['categories' => $fresh['categories'], 'stale' => false];
            } catch (Throwable) {
                // Never expose provider responses or credentials in the editor.
            }
        }
        Result::check(! empty($saved['categories']));

        return ['categories' => $saved['categories'], 'stale' => true];
    }

    private function refresh(#[\SensitiveParameter] array $settings, ?array $saved): array
    {
        $auth = Result::json(EbayOAuth::token($settings, [
            'grant_type' => 'client_credentials', 'scope' => EbayOAuth::SCOPE,
        ]));
        Result::check(is_string($auth['access_token'] ?? null) && filled($auth['access_token']));
        $api = Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(18)
            ->withToken($auth['access_token'])->baseUrl(EbayEnvironment::api().'/commerce/taxonomy/v1');
        $root = Result::json((clone $api)->get('get_default_category_tree_id', ['marketplace_id' => 'EBAY_GB']));
        $id = Result::id($root['categoryTreeId'] ?? null);
        $version = Result::id($root['categoryTreeVersion'] ?? null);
        Result::check(ctype_digit($id));
        if ($saved && $saved['id'] === $id && $saved['version'] === $version) {
            $categories = $saved['categories'];
        } else {
            $tree = Result::json($api->withHeaders(['Accept-Encoding' => 'gzip'])->get('category_tree/'.$id));
            Result::check(($tree['categoryTreeId'] ?? null) === $id && ($tree['categoryTreeVersion'] ?? null) === $version
                && (empty($tree['applicableMarketplaceIds']) || in_array('EBAY_GB', $tree['applicableMarketplaceIds'], true)));
            $categories = $this->branches($tree['rootCategoryNode']['childCategoryTreeNodes'] ?? []);
            Result::check($categories !== []);
        }

        return compact('id', 'version', 'categories') + ['checked' => now()->timestamp];
    }

    /** Only leaf categories have selectable IDs. Discard links and other provider metadata. */
    private function branches(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            $name = trim($node['category']['categoryName'] ?? '');
            Result::check($name !== '');
            if (! empty($node['childCategoryTreeNodes'])) {
                $children = $this->branches($node['childCategoryTreeNodes']);
                if ($children) {
                    $result[] = compact('name', 'children');
                }
            } elseif (($node['leafCategoryTreeNode'] ?? false) === true) {
                $id = Result::id($node['category']['categoryId'] ?? null);
                Result::check(ctype_digit($id));
                $result[] = compact('name', 'id');
            }
        }

        return $result;
    }
}
