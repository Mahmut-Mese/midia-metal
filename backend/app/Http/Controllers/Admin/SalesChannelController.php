<?php

namespace App\Http\Controllers\Admin;

use App\Channels\AmazonSandbox;
use App\Channels\CatalogueReview;
use App\Channels\ChannelApproval;
use App\Channels\ChannelConnections;
use App\Channels\ChannelDrafts;
use App\Channels\ChannelOrders;
use App\Channels\ChannelPreparation;
use App\Channels\EbayCategories;
use App\Channels\EbayEnvironment;
use App\Channels\GoogleAds;
use App\Channels\GoogleMerchant;
use App\Channels\ProductPublication;
use App\Channels\SellerCatalogue;
use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Product;
use App\Support\CheckoutCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

class SalesChannelController extends Controller
{
    public function __construct(private ChannelConnections $connections) {}

    public function ebayCategories(EbayCategories $categories)
    {
        try {
            return response()->json($categories->catalogue());
        } catch (Throwable) {
            abort(503, 'eBay UK categories are temporarily unavailable.');
        }
    }

    public function amazonSandbox(Request $request, AmazonSandbox $sandbox)
    {
        abort_unless($request->user()->job_role === AdminUser::SUPER_ADMIN, 403);
        abort_unless(AmazonSandbox::available(), 404);
        abort_if($request->all() !== [], 422, 'The sandbox test accepts no parameters.');

        return response()->json(['amazon_sandbox' => $sandbox->preview(refresh: true)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function listing(Request $request, string $view, ChannelApproval $approval)
    {
        abort_unless(in_array($view, ChannelDrafts::DESTINATIONS, true) && EbayEnvironment::allows($view), 404);
        $data = $request->validate([
            'action' => 'required|in:approve,withdraw,release',
            'sku' => 'required|string|max:40', 'confirmed' => 'accepted', 'review' => 'required|string|size:64',
        ]);
        $approval->change($view, $data['sku'], $data['action'], $data['review'], $request->user()->id);

        return response()->json(['recorded' => true])->header('Cache-Control', 'private, no-store');
    }

    private function connection(string $view, bool $check = false): array
    {
        $connection = $check ? $this->connections->check($view) : $this->connections->status($view);
        if ($view === 'amazon-uk' && AmazonSandbox::available()) {
            $connection['environment'] = 'sandbox';
        }
        if ($view === 'ebay-uk') {
            $environment = config('marketplaces.ebay_environment');
            $connection['environment'] = in_array($environment, ['sandbox', 'production'], true) ? $environment : null;
        }

        return $connection;
    }

    public function checkConnection(string $view)
    {
        abort_unless(in_array($view, ChannelDrafts::DESTINATIONS, true), 404);
        $connection = $this->connection($view, check: true);
        $result = [
            'view' => $view, 'connected' => $connection['status'] === 'verified', 'connection' => $connection,
        ];
        // QA has no scheduled catalogue sync. Only an explicit sandbox check may refresh offers here.
        if ($result['connected'] && $view === 'ebay-uk' && app()->environment('qa')
            && EbayEnvironment::sandbox() && config('marketplaces.catalogue.ebay-uk.read') === true) {
            try {
                $result['offers_refreshed'] = app(SellerCatalogue::class)->run($view, readOnly: true) !== 'disabled';
            } catch (Throwable) {
                // Keep verified access independent of snapshot errors and never expose provider responses.
                $result['offers_refreshed'] = false;
            }
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function __invoke(Request $request, string $view, ChannelOrders $orders, ChannelDrafts $drafts,
        CheckoutCalculator $pricing, ChannelPreparation $preparation, CatalogueReview $review)
    {
        abort_unless(in_array($view, ['website', ...ChannelDrafts::DESTINATIONS], true), 404);
        $website = $view === 'website';
        $request->validate([
            'search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1',
            'catalogue' => $website ? ['sometimes', 'string', Rule::in(CatalogueReview::FILTERS)] : 'prohibited',
        ]);
        $filters = $orders->filters($request, $view);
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
        $catalogue = $website ? $review->filter($base, $request->input('catalogue')) : null;
        if (($search = trim((string) $request->input('search'))) !== '') {
            $base->where(fn ($q) => $q->where('p.name', 'like', "%$search%")->orWhere('p.product_code', 'like', "%$search%")->orWhere('i.sku', 'like', "%$search%"));
        }
        $page = $base->orderBy('p.name')->orderBy('p.id')->orderBy('i.sku')->paginate(15, ['p.id as product_id', 'i.id as item_id']);
        $products = Product::with('catalogItems.channelDrafts')->findMany($page->pluck('product_id'))->keyBy('id');
        $contexts = $website ? [] : $preparation->forItems($products->pluck('catalogItems')->collapse());
        $google = ! $website && ! $marketplace;
        $statuses = $google ? app(GoogleMerchant::class)->statuses($view, $page->pluck('item_id')->all()) : [];
        $snapshot = $marketplace ? ChannelApproval::snapshotTime($view) : null;
        $live = $snapshot ? DB::table('channel_listings as l')
            ->join('channel_candidate_offers as o', fn ($join) => $join->on('l.channel', '=', 'o.channel')->on('o.listing_id', '=', 'l.remote_listing_id'))
            ->join('catalog_items as c', fn ($join) => $join->on('l.item_id', '=', 'c.id')->on('o.sku', '=', 'c.sku'))
            ->where('l.channel', $view)->where('l.approved_account', ChannelApproval::account($view))
            ->whereNotNull('l.approved_at')->where('o.live', true)->pluck('l.item_id')->flip() : collect();
        $canApprove = ! $website && (! $marketplace || $snapshot) && ChannelApproval::enabled($view);
        $receipts = $view === 'amazon-uk' && AmazonSandbox::available()
            ? ProductPublication::receipts($page->pluck('item_id')->all()) : null;
        $rows = $page->getCollection()->map(function ($row) use ($products, $website, $marketplace, $view, $drafts, $pricing, $catalogue, $contexts, $statuses, $live, $snapshot, $canApprove, $receipts) {
            $product = $products->get($row->product_id);
            $item = $product?->catalogItems->firstWhere('id', $row->item_id);
            $draft = $item?->channelDrafts->firstWhere('channel', $view);
            if (! $product || (! $website && ! $draft) || ($row->item_id && ! $item)) {
                return null;
            }
            $price = $item ? $pricing->itemPricePence($product, $item->selection) : null;
            // A candidate offer can change independently of the inventory revision.
            $issues = $website ? ($catalogue['issues'][$product->id] ?? [])
                : $drafts->issues($product, $item, $price, $view, $contexts[$item->id]);
            $checked = $draft && $draft->checked_version === $product->inventory_version && $draft->issues === $issues;
            $status = $website ? match (true) {
                $product->price_on_request => 'Enquiry',
                ! $item => 'Review options',
                $issues !== [] => 'Review specifications',
                $product->track_stock && $item->available() <= 0 => 'Out of stock',
                default => 'On website',
            } : 'Draft';
            if ($marketplace && $draft->approved_at) {
                $status = $live->has($item->id) ? 'Live' : match ($draft->sync_state) {
                    'synced' => $snapshot ? 'Inactive' : 'Check sync',
                    'withdraw', 'closing' => 'Withdrawing',
                    'closed' => 'Closed',
                    'ready' => 'Approved',
                    default => 'Pending',
                };
                if ($draft->approved_account !== ChannelApproval::account($view)) {
                    $status = 'Account changed';
                }
                if ($draft->sync_issue) {
                    array_unshift($issues, $draft->sync_issue);
                }
            } elseif (isset($statuses[$item?->id])) {
                $external = $statuses[$item->id];
                $status = $external['status'];
                $issues = array_values(array_unique([...$external['issues'], ...$issues]));
            }
            $units = match (true) {
                ! $product->track_stock || ! $item || $item->on_hand === null => null,
                $marketplace => $contexts[$item->id]['preparation'][explode('-', $view)[0].'_allocated'],
                default => $item->available(),
            };

            $action = null;
            if (! $website && EbayEnvironment::allows($view)) {
                if ($draft->approved_at && $draft->approved_account === ChannelApproval::account($view)) {
                    $action = match ($draft->sync_state) {
                        'closed' => 'release',
                        'ready', 'pending', 'synced', null => 'withdraw',
                        default => null,
                    };
                } elseif (! $draft->approved_at && $canApprove && ! $issues) {
                    $action = 'approve';
                }
            }

            return [
                'decision' => $action ? ['action' => $action, 'review' => ChannelApproval::reviewToken($draft, $product, $action)] : null,
                'product_id' => $product->id, 'name' => $product->name, 'image' => $product->image,
                'item_id' => $item?->id, 'sku' => $item?->sku ?? $product->product_code,
                'size' => $item ? implode(' · ', $item->selection) : '',
                'price_pence' => $marketplace ? ($draft->price_override_pence ?? $price) : $price, 'status' => $status,
                'stock_units' => $units, 'planned' => $marketplace && $draft->planned_units !== null && ! $draft->approved_at,
                'shared_stock' => $marketplace && $item && array_key_exists(explode('-', $view)[0], $contexts[$item->id]['stock_limits']),
                'approved' => (bool) $draft?->approved_at,
                ...($receipts === null ? [] : ['sandbox_status' => $issues ? 'blocked' : match ($receipts[$item->id] ?? null) {
                    'sandbox_accepted' => 'accepted',
                    'sandbox_failed' => 'failed',
                    default => 'draft',
                }]),
                'issues' => $issues, 'checked_at' => $checked ? $draft->checked_at?->toIso8601String() : null,
            ];
        })->filter()->values();

        // Catalogue editors need listing data only. Keep buyer references, sales and ad spend in the management view.
        $summary = $request->user()->job_role === AdminUser::SUPER_ADMIN ? $orders->summary($filters) : null;
        $connection = $website ? null : $this->connection($view);

        return response()->json([
            'view' => $view, 'connected' => $website || $connection['status'] === 'verified',
            ...($view === 'amazon-uk' && $request->user()->job_role === AdminUser::SUPER_ADMIN && AmazonSandbox::available()
                ? ['amazon_sandbox' => app(AmazonSandbox::class)->preview()] : []),
            'connection' => $connection, 'as_of' => now()->toIso8601String(),
            'ads' => $view === 'google-ads' && $summary !== null ? app(GoogleAds::class)->summary($filters, $summary['sales_pence']) : null,
            'product_count' => $productCount, 'item_count' => $itemCount, 'live_count' => $website ? $itemCount : ($google ? app(GoogleMerchant::class)->liveCount($view) : $live->count()),
            'offers_checked_at' => $snapshot ? CarbonImmutable::parse($snapshot, 'UTC')->toIso8601String() : null,
            'catalogue_counts' => $catalogue['counts'] ?? null,
            'orders' => $summary, 'items' => $rows, 'total' => $page->total(),
            'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
