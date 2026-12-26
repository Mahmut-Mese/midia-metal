<?php

namespace App\Http\Controllers\Admin;

use App\Channels\ChannelConnections;
use App\Channels\ChannelDrafts;
use App\Channels\ChannelOrders;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\CheckoutCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesChannelController extends Controller
{
    public function __construct(private ChannelConnections $connections) {}

    public function checkConnection(string $view)
    {
        abort_unless(in_array($view, ChannelDrafts::DESTINATIONS, true), 404);
        $connection = $this->connections->check($view);

        return response()->json([
            'view' => $view, 'connected' => $connection['status'] === 'verified', 'connection' => $connection,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function __invoke(Request $request, string $view, ChannelOrders $orders, ChannelDrafts $drafts, CheckoutCalculator $pricing)
    {
        abort_unless(in_array($view, ['website', ...ChannelDrafts::DESTINATIONS], true), 404);
        $request->validate(['search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);
        $filters = $orders->filters($request, $view);
        $website = $view === 'website';
        $marketplace = in_array($view, ChannelDrafts::MARKETPLACES, true);
        // Products with no sellable item still need a single website row for
        // enquiries or option review. Drafts always identify a specific item.
        $base = DB::table('products as p')
            ->leftJoin('catalog_items as i', fn ($join) => $join->on('i.product_id', '=', 'p.id')->whereNull('i.retired_at'));
        if ($website) {
            $base->where('p.active', true);
        } else {
            $base->join('channel_listings as d', 'd.item_id', '=', 'i.id')->where('d.channel', $view);
        }
        $productCount = (clone $base)->distinct()->count('p.id');
        $itemCount = (clone $base)->count();
        if (($search = trim((string) $request->input('search'))) !== '') {
            $base->where(fn ($q) => $q->where('p.name', 'like', "%$search%")->orWhere('p.product_code', 'like', "%$search%")->orWhere('i.sku', 'like', "%$search%"));
        }
        $page = $base->orderBy('p.name')->orderBy('p.id')->orderBy('i.sku')->paginate(15, ['p.id as product_id', 'i.id as item_id']);
        $products = Product::with('catalogItems.channelDrafts')->findMany($page->pluck('product_id'))->keyBy('id');
        $rows = $page->getCollection()->map(function ($row) use ($products, $website, $marketplace, $view, $drafts, $pricing) {
            $product = $products->get($row->product_id);
            $item = $product?->catalogItems->firstWhere('id', $row->item_id);
            $draft = $item?->channelDrafts->firstWhere('channel', $view);
            if (! $product || (! $website && ! $draft) || ($row->item_id && ! $item)) {
                return null;
            }
            $price = $item ? $pricing->itemPricePence($product, $item->selection) : null;
            $checked = $draft && $draft->checked_version === $product->inventory_version;
            $issues = $website ? [] : ($checked ? $draft->issues : $drafts->issues($product, $item, $price));
            $status = $website ? match (true) {
                $product->price_on_request => 'Enquiry',
                ! $item => 'Review options',
                $product->track_stock && $item->available() <= 0 => 'Out of stock',
                default => 'On website',
            } : 'Draft';

            return [
                'product_id' => $product->id, 'name' => $product->name, 'image' => $product->image,
                'item_id' => $item?->id, 'sku' => $item?->sku ?? $product->product_code,
                'size' => $item ? implode(' · ', $item->selection) : '',
                'price_pence' => $marketplace ? ($draft->price_override_pence ?? $price) : $price, 'status' => $status,
                'issues' => $issues, 'checked_at' => $checked ? $draft->checked_at?->toIso8601String() : null,
            ];
        })->filter()->values();

        $connection = $website ? null : $this->connections->status($view);

        return response()->json([
            'view' => $view, 'connected' => $website || $connection['status'] === 'verified',
            'connection' => $connection, 'as_of' => now()->toIso8601String(),
            'ads' => $view === 'google-ads' ? ['spend_pence' => null, 'roas' => null] : null,
            'product_count' => $productCount, 'item_count' => $itemCount, 'live_count' => $website ? $itemCount : 0,
            'orders' => $orders->summary($filters), 'items' => $rows, 'total' => $page->total(),
            'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
