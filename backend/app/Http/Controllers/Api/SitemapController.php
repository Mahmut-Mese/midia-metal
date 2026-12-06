<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\PortfolioProject;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Service;

class SitemapController extends Controller
{
    public function __invoke()
    {
        $entries = [];
        foreach ([Product::class => '/shop/', ProductCategory::class => '/shop/category/', BlogPost::class => '/blog/', Service::class => '/services/', PortfolioProject::class => '/portfolio/'] as $model => $prefix) {
            foreach ($model::where('active', true)->orderBy('id')->get(['id', 'slug', 'updated_at']) as $record) {
                if (! $record->slug && $model === ProductCategory::class) {
                    continue;
                }
                // A stock administration, sorting or private project edit can change updated_at
                // without changing these public pages. Only publish dates tied to editorial content.
                $entries[] = [
                    'path' => $prefix.rawurlencode($record->slug ?: $record->id),
                    'lastmod' => $model === BlogPost::class ? $record->updated_at?->toAtomString() : null,
                ];
            }
        }

        return response()->json($entries);
    }
}
