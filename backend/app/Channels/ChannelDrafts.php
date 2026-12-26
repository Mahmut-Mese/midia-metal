<?php

namespace App\Channels;

use App\Models\CatalogItem;
use App\Models\Product;
use App\Support\CheckoutCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChannelDrafts
{
    public const MARKETPLACES = ['amazon-uk', 'ebay-uk'];

    public const DESTINATIONS = [...self::MARKETPLACES, 'google-shopping', 'google-ads'];

    public function __construct(private CheckoutCalculator $pricing) {}

    /** Called with the parent and inventory locked, after reconciling item identities. */
    public function save(Product $product, array $changes, ?int $actor): void
    {
        if (! $changes) {
            return;
        }
        $items = $product->catalogItems()->pluck('id')->flip();
        $seen = [];
        foreach ($changes as $change) {
            $item = $change['item_id'];
            $channel = $change['channel'];
            if (! isset($items[$item]) || isset($seen[$item][$channel])) {
                throw ValidationException::withMessages(['channel_changes' => 'Select each destination once for an existing size of this product.']);
            }
            $seen[$item][$channel] = true;
            $price = $change['price_override_pence'] ?? null;
            if ($price !== null && (! in_array($channel, self::MARKETPLACES, true) || ! $change['selected'])) {
                throw ValidationException::withMessages(['channel_changes' => 'Only selected Amazon or eBay drafts can have a separate price.']);
            }
            $key = ['item_id' => $item, 'channel' => $channel];
            $query = DB::table('channel_listings')->where($key);
            $old = $query->lockForUpdate()->first();
            $before = $old ? ['price_override_pence' => $old->price_override_pence] : null;
            $after = $change['selected'] ? ['price_override_pence' => $price === null ? null : (int) $price] : null;
            if ($before === $after) {
                continue;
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

    public function forEditor(Product $product): array
    {
        return $product->catalogItems->map(function (CatalogItem $item) use ($product) {
            $price = $this->pricing->itemPricePence($product, $item->selection);

            return [
                'item_id' => $item->id, 'sku' => $item->sku, 'size' => implode(' · ', $item->selection),
                'website_price_pence' => $price, 'issues' => $this->issues($product, $item, $price),
                'drafts' => $item->channelDrafts->map->only(['channel', 'price_override_pence'])->values(),
            ];
        })->values()->all();
    }

    public function issues(Product $product, CatalogItem $item, int $price): array
    {
        $issues = [];
        if (! $product->active) {
            $issues[] = 'Activate the product.';
        }
        if (! $product->track_stock || $item->on_hand === null) {
            $issues[] = 'Count stock and enable Track Stock.';
        } elseif ($item->available() <= 0) {
            $issues[] = 'No available stock.';
        }
        if ($product->price_on_request || $price <= 0) {
            $issues[] = 'Set a fixed website price.';
        }
        if (! $product->image) {
            $issues[] = 'Add a product photo.';
        }
        $variant = collect($product->variants)->firstWhere('item_id', $item->id);
        if (($variant['shipping_weight_kg'] ?? $product->shipping_weight_kg) <= 0) {
            $issues[] = 'Check packed weight.';
        }
        if (! empty($product->specifications['Specification review'])) {
            $issues[] = 'Review the product specifications.';
        }

        return $issues;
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
                $issues = $this->issues($product, $item, $price);
                DB::table('channel_listings')->where('id', $draft->id)->update([
                    'checked_at' => now(), 'checked_version' => $product->inventory_version,
                    'issues' => json_encode($issues, JSON_THROW_ON_ERROR),
                ]);
                $this->log(['item_id' => $item->id, 'channel' => $draft->channel], $product, null, 'check_draft', null, ['issues' => $issues]);

                return 1;
            }, 3);
        }

        return $count;
    }
}
