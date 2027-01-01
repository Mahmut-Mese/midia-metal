<?php

namespace App\Channels;

use App\Models\CatalogItem;
use App\Models\Product;
use App\Shipping\CarrierRoutingPolicy;
use App\Support\CheckoutCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChannelDrafts
{
    public const MARKETPLACES = ['amazon-uk', 'ebay-uk'];

    public const DESTINATIONS = [...self::MARKETPLACES, 'google-shopping', 'google-ads'];

    public function __construct(
        private CheckoutCalculator $pricing,
        private ChannelPreparation $preparation,
        private CarrierRoutingPolicy $routing,
    ) {}

    /** Expand the new product's choices only after inventory has assigned the real item IDs. */
    public function createInitial(Product $product, array $destinations, ?int $actor): void
    {
        $items = $product->catalogItems;
        if (! $product->wasRecentlyCreated || $product->price_on_request || $items->isEmpty()) {
            throw ValidationException::withMessages(['initial_channels' => 'Choose sales channels for a new fixed-price product with complete options.']);
        }

        $changes = [];
        foreach ($items as $item) {
            foreach ($destinations as $destination) {
                $changes[] = ['item_id' => $item->id, 'selected' => true] + $destination;
            }
        }
        $this->save($product, $changes, $actor);

        // Check just these drafts in the creation transaction, without running the queue.
        $contexts = $this->preparation->forItems($items);
        foreach ($items as $item) {
            $price = $this->pricing->itemPricePence($product, $item->selection);
            foreach ($destinations as $destination) {
                $this->checkDraft($product, $item, $price, $destination['channel'], $contexts[$item->id]);
            }
        }
    }

    /** Check draft settings both before and after new rows receive inventory IDs. */
    public static function assertSelections(array $changes): void
    {
        $seen = [];
        foreach ($changes as $change) {
            $item = $change['item_id'] ?? $change['variant_index'];
            $channel = $change['channel'];
            if (isset($seen[$item][$channel])) {
                throw ValidationException::withMessages(['channel_changes' => 'Select each destination once for each size.']);
            }
            $seen[$item][$channel] = true;
            if (isset($change['price_override_pence']) && (! in_array($channel, self::MARKETPLACES, true) || ! $change['selected'])) {
                throw ValidationException::withMessages(['channel_changes' => 'Only selected Amazon or eBay drafts can have a separate price.']);
            }
        }
    }

    /** Called with the parent and inventory locked, after reconciling item identities. */
    public function save(Product $product, array $changes, ?int $actor): void
    {
        if (! $changes) {
            return;
        }
        self::assertSelections($changes);
        $items = $product->catalogItems()->pluck('id')->flip();
        foreach ($changes as $change) {
            $item = $change['item_id'];
            $channel = $change['channel'];
            if (! isset($items[$item])) {
                throw ValidationException::withMessages(['channel_changes' => 'Select each destination once for an existing size of this product.']);
            }
            $price = $change['price_override_pence'] ?? null;
            $key = ['item_id' => $item, 'channel' => $channel];
            $query = DB::table('channel_listings')->where($key);
            $old = $query->lockForUpdate()->first();
            $before = $old ? ['price_override_pence' => $old->price_override_pence] : null;
            $after = $change['selected'] ? ['price_override_pence' => $price === null ? null : (int) $price] : null;
            if ($before === $after) {
                continue;
            }
            if (! $after && ($old->approved_at || $old->sync_state)) {
                throw ValidationException::withMessages(['channel_changes' => 'Withdraw the approved listing before removing its draft.']);
            }
            if (! $after) {
                $query->delete();
            } elseif ($old) {
                $query->update($after + ['updated_at' => now()]);
            } else {
                DB::table('channel_listings')->insert($key + $after + ['created_at' => now(), 'updated_at' => now()]);
            }
            $this->log($key, $product, $actor, $after ? 'save_draft' : 'remove_draft', $before, $after);
        }
    }

    private function log(array $key, Product $product, ?int $actor, string $action, ?array $before, ?array $after): void
    {
        DB::table('channel_events')->insert($key + [
            'revision' => $product->inventory_version, 'admin_id' => $actor, 'action' => $action,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function forEditor(Product $product, ?array $prepared = null): array
    {
        $prepared ??= $this->preparation->forItems($product->catalogItems);

        return $product->catalogItems->map(function (CatalogItem $item) use ($product, $prepared) {
            $price = $this->pricing->itemPricePence($product, $item->selection);
            $context = $prepared[$item->id];
            $readiness = [];
            foreach (self::DESTINATIONS as $channel) {
                $readiness[$channel] = $this->issues($product, $item, $price, $channel, $context);
            }

            return $context + [
                'item_id' => $item->id, 'sku' => $item->sku, 'size' => implode(' · ', $item->selection),
                'website_price_pence' => $price, 'issues' => $this->issues($product, $item, $price),
                'readiness' => $readiness,
                'has_approved_listing' => $item->channelDrafts->contains(fn ($draft) => $draft->approved_at !== null),
                'drafts' => $item->channelDrafts->map->only(['channel', 'price_override_pence'])->values(),
            ];
        })->values()->all();
    }

    /** Local prerequisites only. A clear list grants no permission to publish. */
    public function issues(Product $product, CatalogItem $item, int $price, ?string $channel = null, ?array $context = null): array
    {
        $market = match ($channel) {
            'amazon-uk' => 'amazon',
            'ebay-uk' => 'ebay',
            default => null,
        };
        $context ??= $channel ? $this->preparation->forItems([$item])[$item->id] : null;
        $issues = [];
        if (! $product->active) {
            $issues[] = 'Activate the product.';
        }
        if (! $product->track_stock || $item->on_hand === null) {
            $issues[] = 'Count stock and enable Track Stock.';
        } elseif ($market && $context['preparation'][$market.'_allocated'] < 1) {
            $issues[] = array_key_exists($market, $context['stock_limits'] ?? [])
                ? 'Check available stock and the channel limit.'
                : 'Allocate stock to '.($market === 'amazon' ? 'Amazon UK' : 'eBay UK').'.';
        } elseif ($market && $context['preparation'][$market.'_allocated'] > $item->available() + $item->{$market.'_allocated'}) {
            $issues[] = 'Stock changed. Reduce the planned quantity before approval.';
        } elseif (! $market && $item->available() <= 0) {
            $issues[] = 'No available stock.';
        }
        if ($product->price_on_request || $price <= 0) {
            $issues[] = 'Set a fixed website price.';
        }
        if (! $product->image) {
            $issues[] = 'Add a product photo.';
        }
        if (blank($product->name) || blank($item->sku) || blank($product->product_code)) {
            $issues[] = 'Check the product name and product code (SKU).';
        }
        if (blank(strip_tags((string) $product->description))) {
            $issues[] = 'Add a product description.';
        }
        $variant = collect($product->variants)->firstWhere('item_id', $item->id);
        $parcel = [
            'weight' => $variant['shipping_weight_kg'] ?? $product->shipping_weight_kg,
            'length' => $variant['shipping_length_cm'] ?? $product->shipping_length_cm,
            'width' => $variant['shipping_width_cm'] ?? $product->shipping_width_cm,
            'height' => $variant['shipping_height_cm'] ?? $product->shipping_height_cm,
        ];
        if ($parcel['weight'] <= 0) {
            $issues[] = 'Check packed weight.';
        }
        if (min($parcel['length'], $parcel['width'], $parcel['height']) <= 0) {
            $issues[] = 'Check packed length, width and height.';
        }
        if (! empty($product->specifications['Specification review'])) {
            $issues[] = 'Review the product specifications.';
        }
        if ($channel === null) {
            return $issues;
        }

        $profile = $context['preparation'];
        if (blank($profile['brand'])) {
            $issues[] = 'Add the brand.';
        }
        if (blank($profile['gtin']) && blank($profile['gtin_exemption'])) {
            $issues[] = 'Enter the GTIN or document why this item has no GTIN.';
        }
        if (! $market) {
            return $issues;
        }
        if (blank($profile['manufacturer'])) {
            $issues[] = 'Add the manufacturer.';
        }
        if (blank($profile[$market.'_category'])) {
            $issues[] = 'Choose a marketplace category.';
        }
        $class = $variant['shipping_class'] ?? $product->shipping_class ?? 'standard';
        if ($class === 'freight' || (min($parcel) > 0 && $this->routing->route($parcel, $class) !== 'dpd')) {
            $issues[] = 'Review delivery for freight or oversized items outside the standard DPD workflow.';
        }
        $matches = $context['matches'][$channel] ?? [];
        $decision = $profile[$market.'_match'];
        if ($decision === 'new') {
            if ($market === 'amazon' && blank($profile['gtin'])) {
                $issues[] = 'Supply the GTIN to match an existing UK ASIN or create the product in Seller Central.';
            }
            if ($market === 'ebay') {
                if (filled($profile['ebay_category']) && ! ctype_digit((string) $profile['ebay_category'])) {
                    $issues[] = 'Choose a valid eBay UK category.';
                }
                if (strlen((string) $profile['gtin']) === 14 || (! $profile['gtin'] && blank($profile['mpn']))) {
                    $issues[] = 'Use an EAN or UPC, or an exemption with a manufacturer part number.';
                }
                if (mb_strlen(trim($product->name.' '.implode(' ', $item->selection))) > 80) {
                    $issues[] = 'Shorten the eBay title including size to 80 characters.';
                }
            }
        }
        if ($decision === 'external') {
            $issues[] = 'This listing is managed outside Midia.';
        } elseif ($decision === 'link') {
            $linked = collect($matches)->firstWhere('listing_id', '===', $profile[$market.'_listing_id']);
            if (! $linked || ! empty($linked['conflict'])) {
                $issues[] = 'Recheck the linked listing. Its details no longer match.';
            } elseif (! empty($linked['read_only'])) {
                $issues[] = 'This offer is read-only. Review the seller portal before requesting sync.';
            }
        } elseif ($decision !== 'new' || $matches) {
            $issues[] = $matches ? 'Review possible existing listings.' : 'Review whether this needs a new listing.';
        }

        return $issues;
    }

    private function checkDraft(Product $product, CatalogItem $item, int $price, string $channel, ?array $context = null): void
    {
        $key = ['item_id' => $item->id, 'channel' => $channel];
        $issues = $this->issues($product, $item, $price, $channel, $context);
        DB::table('channel_listings')->where($key)->update([
            'checked_at' => now(), 'checked_version' => $product->inventory_version,
            'issues' => json_encode($issues, JSON_THROW_ON_ERROR),
        ]);
        $this->log($key, $product, null, 'check_draft', null, ['issues' => $issues]);
    }

    /** Local checks only. Each short transaction locks product first, then the
     * draft and its version. No network I/O, no external accounts or offers. */
    public function checkPending(): int
    {
        $start = hrtime(true);
        $pending = DB::table('channel_listings as d')
            ->join('catalog_items as i', 'd.item_id', '=', 'i.id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->whereNull('i.retired_at')
            ->where(fn ($q) => $q->whereNull('d.checked_version')->orWhereColumn('d.checked_version', '<', 'p.inventory_version'))
            ->orderBy('d.id')->limit(100)->get(['d.id', 'i.product_id']);
        $count = 0;
        foreach ($pending as $row) {
            if (hrtime(true) - $start >= 20_000_000_000) {
                break;
            }
            $count += DB::transaction(function () use ($row) {
                $product = Product::lockForUpdate()->find($row->product_id);
                $draft = DB::table('channel_listings')->where('id', $row->id)->lockForUpdate()->first();
                if (! $product || ! $draft || $draft->checked_version === $product->inventory_version) {
                    return 0;
                }
                $item = $product->catalogItems()->findOrFail($draft->item_id);
                $price = $this->pricing->itemPricePence($product, $item->selection);
                $this->checkDraft($product, $item, $price, $draft->channel);

                return 1;
            }, 3);
        }

        return $count;
    }
}
