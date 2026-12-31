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

    private function sync(ChannelListing $candidate, string $account): void
    {
        // Persist the intent before the network call. An interrupted write must be reconciled by reading.
        $task = DB::transaction(function () use ($candidate, $account) {
            $product = Product::lockForUpdate()->findOrFail(CatalogItem::whereKey($candidate->item_id)->value('product_id'));
            $item = $product->catalogItems()->lockForUpdate()->findOrFail($candidate->item_id);
            $draft = ChannelListing::lockForUpdate()->findOrFail($candidate->id);
            if (! $draft->approved_at || $draft->approved_account !== $account) {
                return null;
            }
            $channel = $draft->channel;
            $market = explode('-', $channel)[0];
            $offer = ChannelApproval::offer($draft);
            $context = $this->preparation->forItems([$item])[$item->id];
            $matches = $context['matches'][$channel];
            $profile = $context['preparation'];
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
                if (! $offer || $offer->price_pence != $draft->sent_price || $offer->quantity === null
                    || $offer->quantity > $draft->sent_quantity) {
                    return $this->hold($draft, 'Awaiting seller confirmation. Check the listing before retrying.');
                }
                $draft->sync_state = 'synced';
            }
            if (($draft->remote_listing_id && ! $offer) || (! $draft->remote_listing_id && $matches)) {
                return $this->hold($draft, 'Reconcile missing or duplicate offers with the seller portal.');
            }
            $price = $this->pricing->itemPricePence($product, $item->selection);
            $issues = $this->drafts->issues($product, $item, $price, $channel, $context);
            $units = $item->{$market.'_allocated'};
            $price = $draft->price_override_pence ?? $price;
            if (! $product->active && $offer) {
                // Pause sales without releasing the physical reserve.
                $units = 0;
                $price = $offer->price_pence;
            } elseif ($issues && $units > 0) {
                return $this->hold($draft, $issues[0]);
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

                    return $this->hold($draft, null);
                }
                // Do not overwrite a reduction on the seller side with an old local count.
                if ($product->active && $offer->quantity < $units && ($draft->sent_quantity === null || $offer->quantity != $draft->sent_quantity)) {
                    return $this->hold($draft, 'Reconcile the seller stock reduction and recent orders before restocking.');
                }
            }
            if ($units > 0 && ! $this->orders->fresh($channel)) {
                return $this->hold($draft, 'Complete the order import and resolve stock exceptions first.');
            }
            if ($price <= 0) {
                return $this->hold($draft, 'Check the selling price.');
            }
            $draft->sync_state = 'sending';
            $draft->sync_issue = null;
            $draft->sent_price = $price;
            $draft->sent_quantity = $units;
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
            Product::lockForUpdate()->findOrFail($item->product_id);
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
        });
    }

    private function hold(ChannelListing $draft, ?string $issue): null
    {
        $draft->sync_issue = $issue;
        $draft->touch();

        return null;
    }
}
