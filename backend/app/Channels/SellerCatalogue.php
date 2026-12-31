<?php

namespace App\Channels;

use App\Models\CatalogItem;
use App\Models\ChannelListing;
use App\Models\Product;
use App\Support\CheckoutCalculator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class SellerCatalogue
{
    public function __construct(
        private ChannelConnections $connections,
        private MarketplaceOrderSync $orders,
        private SellerListings $api,
        private ChannelPreparation $preparation,
        private ChannelDrafts $drafts,
        private CheckoutCalculator $pricing,
    ) {}

    public function run(string $channel, bool $readOnly = false): string
    {
        if (! in_array($channel, ChannelDrafts::MARKETPLACES, true) || ! EbayEnvironment::allows($channel)
            || config("marketplaces.catalogue.$channel.read") !== true) {
            return 'disabled';
        }
        if ($this->connections->status($channel)['status'] !== 'verified') {
            throw new RuntimeException('Verify the seller account first.');
        }

        return Cache::lock('catalogue:'.$channel, 900)->block(1, function () use ($channel, $readOnly) {
            $account = ChannelApproval::account($channel);
            $rows = $this->api->snapshot($channel);
            // A failed page or malformed result leaves the entire last good snapshot intact.
            DB::transaction(function () use ($channel, $rows, $account) {
                DB::table('channel_candidate_offers')->where('channel', $channel)->delete();
                foreach (array_chunk($rows, 100) as $batch) {
                    $offers = [];
                    foreach ($batch as $row) {
                        $fields = ['listing_id', 'sku', 'gtin', 'title', 'live', 'manageable', 'price_pence', 'quantity'];
                        if (array_diff($fields, array_keys($row)) || blank($row['listing_id']) || ! is_bool($row['live'])
                            || ! is_bool($row['manageable'])) {
                            throw new RuntimeException('Incomplete seller response.');
                        }
                        $offers[] = Arr::only($row, $fields) + ['channel' => $channel, 'created_at' => now(), 'updated_at' => now()];
                    }
                    DB::table('channel_candidate_offers')->insert($offers);
                }
                DB::table('seller_snapshots')->updateOrInsert(['channel' => $channel], ['account' => $account, 'checked_at' => now()]);
            });
            $summary = count($rows).' offers imported';
            if ($readOnly || config("marketplaces.catalogue.$channel.write") !== true) {
                return $summary;
            }

            $failures = 0;
            $started = hrtime(true);
            $drafts = ChannelListing::where('channel', $channel)->whereNotNull('approved_at')
                ->where('approved_account', $account)->where('sync_state', '!=', 'closed')
                ->orderBy('updated_at')->orderBy('id')->get(['id', 'item_id']);
            foreach ($drafts as $candidate) {
                if (hrtime(true) - $started > 60_000_000_000) {
                    break;
                }
                try {
                    $this->sync($candidate, $account);
                } catch (Throwable) {
                    // The provider may have accepted the request. Never replay it based on a timeout.
                    $failures++;
                    ChannelListing::whereKey($candidate->id)->update(['sync_issue' => 'Sync incomplete. Check the seller portal before retrying.']);
                }
            }
            if ($failures) {
                throw new RuntimeException('Review seller sync.');
            }

            return $summary;
        });
    }

    /** An event may only update the quantity of the exact, already approved offer. */
    public function stock(string $channel, int $id): bool
    {
        if (! StockSync::writable($channel) || $this->connections->status($channel)['status'] !== 'verified') {
            return false;
        }

        return Cache::lock('catalogue:'.$channel, 300)->get(function () use ($channel, $id) {
            $account = ChannelApproval::account($channel);
            $draft = ChannelListing::where(['channel' => $channel, 'approved_account' => $account, 'shared_stock' => true])
                ->whereNotNull('approved_at')->whereNotNull('remote_listing_id')
                ->whereIn('sync_state', ['ready', 'synced', 'pending', 'sending'])->find($id);
            if (! $draft) {
                return true; // Already withdrawn or no longer managed.
            }
            $sku = CatalogItem::findOrFail($draft->item_id)->sku;
            $offer = $this->api->inspect($channel, $sku, $draft->remote_listing_id);
            $this->sync($draft, $account, (object) $offer);
            $draft->refresh();

            // Re-read accepted or interrupted writes before deciding whether to retry.
            return $draft->sync_state === 'synced' && $draft->sync_issue === null;
        });
    }

    private function sync(ChannelListing $candidate, string $account, ?object $observed = null): void
    {
        // Persist the intent before the network call. An interrupted write must be reconciled by reading.
        $task = DB::transaction(function () use ($candidate, $account, $observed) {
            $product = Product::lockForUpdate()->findOrFail(CatalogItem::whereKey($candidate->item_id)->value('product_id'));
            $item = $product->catalogItems()->lockForUpdate()->findOrFail($candidate->item_id);
            $draft = ChannelListing::lockForUpdate()->findOrFail($candidate->id);
            if (! $draft->approved_at || $draft->approved_account !== $account) {
                return null;
            }
            $channel = $draft->channel;
            $market = explode('-', $channel)[0];
            $offer = $observed ?? ChannelApproval::offer($draft);
            $context = $this->preparation->forItems([$item])[$item->id];
            $profile = $context['preparation'];
            if ($observed) {
                if (! $draft->shared_stock || ! in_array($draft->sync_state, ['ready', 'synced', 'pending', 'sending'], true)
                    || $profile[$market.'_match'] !== 'link' || $profile[$market.'_listing_id'] !== $draft->remote_listing_id
                    || $observed->listing_id !== $draft->remote_listing_id || $observed->sku !== $item->sku
                    || ($profile['gtin'] && $observed->gtin && $profile['gtin'] !== $observed->gtin)) {
                    return $this->hold($draft, 'Review the seller listing link before updating stock.');
                }
                $context['matches'][$channel] = [(array) $observed];
            }
            $matches = $context['matches'][$channel];
            $linked = collect($matches)->firstWhere('listing_id', '===', $draft->remote_listing_id);
            $closing = in_array($draft->sync_state, ['withdraw', 'closing'], true);
            $inactive = $channel === 'ebay-uk' && $offer && ! $offer->live;
            if ($offer && (! $linked || ! empty($linked['conflict']) || $offer->sku !== $item->sku
                || (! ($closing && $inactive) && (! $offer->manageable || $inactive)))) {
                return $this->hold($draft, 'Check the seller SKU, GTIN and listing ownership.');
            }
            $absent = ! $offer || $inactive;
            if ($draft->sync_state === 'closing') {
                if ($absent) {
                    $draft->sync_state = 'closed';

                    return $this->hold($draft, 'Confirm outstanding sales before releasing stock.');
                }

                return $this->hold($draft, 'Waiting for seller confirmation of withdrawal.');
            }
            if ($draft->sync_state === 'withdraw') {
                if ($absent) {
                    $draft->sync_state = 'closed';

                    return $this->hold($draft, 'Confirm outstanding sales before releasing stock.');
                }
                $draft->sync_state = 'closing';
                $draft->sync_issue = null;
                $draft->save();

                return [$draft, $item, null];
            }
            if (in_array($draft->sync_state, ['pending', 'sending'], true)) {
                // Only a quantity-only write is idempotent. A fresh read of the exact previous
                // quantity permits retry of a reduction, never an ambiguous increase or creation.
                $retryReduction = $observed && $draft->stock_observed !== null
                    && $observed->quantity == $draft->stock_observed && $observed->quantity > $draft->sent_quantity;
                if (! $offer || $offer->price_pence != $draft->sent_price || $offer->quantity === null
                    || ($offer->quantity > $draft->sent_quantity && ! $retryReduction)) {
                    return $this->hold($draft, 'Awaiting seller confirmation. Check the listing before retrying.');
                }
                $draft->sync_state = 'synced';
            }
            if (($draft->remote_listing_id && ! $offer) || (! $draft->remote_listing_id && $matches)) {
                return $this->hold($draft, 'Reconcile missing or duplicate offers with the seller portal.');
            }
            $price = $this->pricing->itemPricePence($product, $item->selection);
            $issues = $this->drafts->issues($product, $item, $price, $channel, $context);
            $units = $profile[$market.'_allocated'];
            $price = $observed ? $observed->price_pence : ($draft->price_override_pence ?? $price);
            $reducing = $draft->shared_stock && $offer && $offer->quantity !== null && $units < $offer->quantity;
            if (! $product->active && $offer) {
                // Pause sales without releasing the physical reserve.
                $units = 0;
                $price = $offer->price_pence;
            } elseif ($issues && $units > 0 && ! $reducing) {
                return $this->hold($draft, $issues[0]);
            }
            if ($reducing && $issues) {
                $price = $offer->price_pence;
            }
            if (! $units && ! $offer) {
                return $this->hold($draft, 'Recheck available units.');
            }
            if ($offer) {
                if ($offer->quantity === null || $offer->price_pence === null) {
                    return $this->hold($draft, 'Verify seller price and quantity.');
                }
                if ((int) $offer->quantity === $units && (int) $offer->price_pence === $price) {
                    $draft->sync_state = 'synced';
                    $draft->sent_price = $price;
                    $draft->sent_quantity = $units;
                    $draft->stock_observed = null;
                    $draft->sold_since_sync = 0;

                    return $this->hold($draft, null);
                }
                // Do not overwrite a reduction on the seller side with an old local count.
                $explained = $draft->shared_stock && $draft->sold_since_sync > 0
                    && $offer->quantity + $draft->sold_since_sync == $draft->sent_quantity;
                if ($product->active && $offer->quantity < $units && ! $explained
                    && ($draft->sent_quantity === null || $offer->quantity != $draft->sent_quantity)) {
                    return $this->hold($draft, 'Reconcile the seller stock reduction and recent orders before restocking.');
                }
            }
            if ($units > 0 && ! $reducing && ! $this->orders->fresh($channel)) {
                return $this->hold($draft, 'Complete the order import and resolve stock exceptions first.');
            }
            if ($draft->shared_stock && $units > 0 && (! $offer || $units > $offer->quantity)) {
                $markets = $item->channelDrafts()->where('shared_stock', true)->whereNotNull('approved_at')
                    ->where('sync_state', '!=', 'closed')->pluck('channel');
                foreach ($markets as $other) {
                    if (! $this->orders->fresh($other) || DB::table('stock_sync_events')->where([
                        'kind' => 'order', 'channel' => $other, 'account' => ChannelApproval::account($other),
                    ])->whereNull('completed_at')->exists()) {
                        return $this->hold($draft, 'Wait for all shared marketplace orders to reconcile before restocking.');
                    }
                }
            }
            if ($price <= 0) {
                return $this->hold($draft, 'Check the selling price.');
            }
            $draft->sync_state = 'sending';
            $draft->sync_issue = null;
            $draft->sent_price = $price;
            $draft->sent_quantity = $units;
            $stockOnly = $observed !== null || ($reducing && $price == $offer->price_pence);
            $draft->stock_observed = $stockOnly ? $offer->quantity : null;
            $draft->sold_since_sync = 0;
            $draft->save();
            $variant = collect($product->variants)->firstWhere('item_id', $item->id);
            $image = $product->image;
            if (str_starts_with((string) $image, '/uploads/')) {
                $image = '/storage'.$image;
            }
            if (! str_starts_with((string) $image, 'https://')) {
                $image = rtrim(config('app.frontend_url'), '/').'/'.ltrim($image, '/');
            }
            $data = Arr::only($profile, ['brand', 'manufacturer', 'gtin', 'mpn', 'gtin_exemption']) + [
                'observed_quantity' => $offer ? (int) $offer->quantity : null,
                'stock_only' => $stockOnly,
                'sku' => $item->sku, 'title' => trim($product->name.' '.implode(' ', $item->selection)),
                'description' => trim(html_entity_decode(strip_tags((string) $product->description))),
                'image' => $image, 'price_pence' => $price, 'quantity' => $units, 'category' => $profile[$market.'_category'],
            ];
            foreach (['weight_kg', 'length_cm', 'width_cm', 'height_cm'] as $key) {
                $data[$key] = $variant['shipping_'.$key] ?? $product->{'shipping_'.$key};
            }

            return [$draft, $item, $data];
        }, 3);
        if (! $task) {
            return;
        }
        [$draft, $item, $data] = $task;
        if ($data === null) {
            $this->api->withdraw($draft->channel, $item->sku, $draft->remote_listing_id);

            return;
        }
        $id = $this->api->publish($draft->channel, $data, $draft->remote_listing_id);
        if (blank($id) || ($draft->remote_listing_id !== null && $draft->remote_listing_id !== $id)) {
            throw new RuntimeException('Unexpected listing identifier.');
        }
        DB::transaction(function () use ($draft, $item, $id) {
            $product = Product::lockForUpdate()->findOrFail($item->product_id);
            $current = ChannelListing::lockForUpdate()->findOrFail($draft->id);
            if ($current->sync_state !== 'sending' || $current->approved_account !== $draft->approved_account) {
                throw new RuntimeException('Reconcile listing manually.');
            }
            $market = explode('-', $draft->channel)[0];
            DB::table('channel_item_profiles')->where('item_id', $item->id)->update([
                $market.'_match' => 'link', $market.'_listing_id' => $id, 'updated_at' => now(),
            ]);
            $current->remote_listing_id = $id;
            $current->sync_state = 'pending';
            $current->save();
            if ($current->shared_stock && $draft->remote_listing_id === null) {
                // A checkout may have committed while creating the listing, before an ID existed.
                $latest = $product->active ? ChannelListing::offered($item->refresh(), $current->planned_units) : 0;
                if ($latest !== (int) $current->sent_quantity) {
                    StockSync::changed($item, $draft->channel);
                }
            }
        });
    }

    private function hold(ChannelListing $draft, ?string $issue): null
    {
        $draft->sync_issue = $issue;
        $draft->touch();

        return null;
    }
}
