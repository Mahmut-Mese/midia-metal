<?php

namespace App\Channels;

use App\Inventory\CatalogInventory;
use App\Models\CatalogItem;
use App\Models\ChannelListing;
use App\Models\Product;
use App\Support\CheckoutCalculator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Approval is a separate operator action. Saving a product cannot opt it into publishing. */
final class ChannelApproval
{
    public static function account(string $channel): string
    {
        $id = in_array($channel, ChannelDrafts::MARKETPLACES, true)
            ? config("marketplaces.$channel.seller")
            : config('marketplaces.google-shopping.account_id').'|'.($channel === 'google-ads' ? config('marketplaces.google-ads.customer_id') : '');

        // Preserve existing production approvals, while isolating identical sandbox seller IDs.
        $prefix = $channel === 'ebay-uk' && EbayEnvironment::sandbox() ? 'sandbox|' : '';

        return hash('sha256', $prefix.$channel.'|'.$id);
    }

    public static function snapshotTime(string $channel): ?string
    {
        return DB::table('seller_snapshots')->where(['channel' => $channel, 'account' => self::account($channel)])
            ->where('checked_at', '>', now()->subMinutes(15))->value('checked_at');
    }

    public static function reviewToken(ChannelListing $draft, Product $product, string $action): string
    {
        return hash_hmac('sha256', json_encode([
            $draft->channel, self::account($draft->channel), $draft->id, $draft->item_id, $draft->sync_state,
            $draft->remote_listing_id, $product->inventory_version, $action,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function change(string $channel, string $sku, string $action, ?string $token = null, ?int $actor = null): void
    {
        $this->require(in_array($channel, ChannelDrafts::DESTINATIONS, true)
            && in_array($action, ['approve', 'withdraw', 'release', 'retry', 'adopt'], true), 'Choose a supported channel and action.');
        $this->require(EbayEnvironment::allows($channel), 'Approvals are disabled for this environment.');
        $marketplace = in_array($channel, ChannelDrafts::MARKETPLACES, true);
        $this->require($marketplace || in_array($action, ['approve', 'withdraw'], true), 'Google supports approve and withdraw.');
        $account = self::account($channel);
        $changed = Cache::lock('catalogue:'.$channel, 900)->get(function () use ($channel, $sku, $action, $marketplace, $account, $token, $actor) {
            return DB::transaction(function () use ($channel, $sku, $action, $marketplace, $account, $token, $actor) {
                $product = Product::lockForUpdate()->findOrFail(CatalogItem::where('sku', $sku)->value('product_id'));
                $items = $product->catalogItems()->lockForUpdate()->get()->keyBy('id');
                $item = $items->firstWhere('sku', '===', $sku);
                $this->require((bool) $item, 'Check the item SKU.');
                $draft = $item->channelDrafts()->where('channel', $channel)->lockForUpdate()->firstOrFail();
                if ($token !== null) {
                    $this->require(hash_equals(self::reviewToken($draft, $product, $action), $token),
                        'This product or approval changed. Reload the channel and review it again.');
                }
                $this->require(! $draft->approved_at || $draft->approved_account === $account, 'The account has changed.');
                $before = $item->balance();
                $field = explode('-', $channel)[0].'_allocated';
                $old = $draft->sync_state;
                if ($action === 'approve') {
                    $this->require(! $draft->approved_at, 'This item already has approval.');
                    $this->verify($channel);
                    $context = app(ChannelPreparation::class)->forItems([$item])[$item->id];
                    $price = app(CheckoutCalculator::class)->itemPricePence($product, $item->selection);
                    $issues = app(ChannelDrafts::class)->issues($product, $item, $price, $channel, $context);
                    $this->require(! $issues, implode(' ', $issues));
                    if ($marketplace) {
                        $this->require((bool) self::snapshotTime($channel), 'Refresh the seller catalogue first.');
                        $market = explode('-', $channel)[0];
                        $draft->remote_listing_id = $context['preparation'][$market.'_listing_id'];
                        $draft->shared_stock = array_key_exists($market, $context['stock_limits']);
                        $draft->sold_since_sync = 0;
                        $draft->stock_observed = null;
                        $units = $context['preparation'][$field];
                        if (! $draft->shared_stock) {
                            $item->$field = $units;
                            $draft->planned_units = null;
                        }
                        if ($draft->remote_listing_id !== null) {
                            $offer = self::offer($draft);
                            $this->require($offer && $offer->manageable && ($channel !== 'ebay-uk' || $offer->live) && $offer->sku === $sku
                                && $offer->quantity !== null && (int) $offer->quantity === $units,
                                'Match the active seller SKU and quantity before taking over this offer.');
                            $draft->sent_quantity = $units;
                            $draft->sent_price = $offer->price_pence;
                        }
                        $draft->sync_state = 'ready';
                    }
                    $draft->approved_account = $account;
                    $draft->approved_at = now();
                } else {
                    $this->require((bool) $draft->approved_at, 'This item has no active approval.');
                    if (! $marketplace) {
                        $draft->approved_account = $draft->approved_at = null;
                    } elseif ($action === 'withdraw') {
                        $this->require(in_array($old, ['ready', 'pending', 'synced'], true), 'Reconcile the previous request before withdrawal.');
                        $draft->sync_state = $draft->remote_listing_id === null ? 'closed' : 'withdraw';
                    } else {
                        $this->verify($channel);
                        $this->require((bool) self::snapshotTime($channel), 'Refresh the seller catalogue first.');
                        $offer = self::offer($draft);
                        if ($action === 'release') {
                            $caughtUp = DB::table('marketplace_order_syncs')->where([
                                'channel' => $channel, 'account' => $account, 'stream' => 'orders',
                            ])->where('completed_through', '>=', $draft->updated_at)->exists();
                            $this->require($old === 'closed' && $caughtUp && (! $offer || ($channel === 'ebay-uk' && ! $offer->live)),
                                'Wait for confirmed closure and a later order import before releasing stock.');
                            $draft->approved_account = $draft->approved_at = $draft->sync_state = $draft->remote_listing_id = null;
                            $draft->sent_price = $draft->sent_quantity = null;
                            if (! $draft->shared_stock) {
                                $draft->planned_units = $item->$field;
                            }
                            $draft->shared_stock = false;
                            $item->$field = 0;
                        } elseif ($action === 'adopt') {
                            $context = app(ChannelPreparation::class)->forItems([$item])[$item->id];
                            $matches = $context['matches'][$channel];
                            $this->require($old === 'sending' && $draft->remote_listing_id === null
                                && count($matches) === 1 && empty($matches[0]['conflict']) && $matches[0]['sku'] === $sku,
                                'Check the uncertain creation against a single matching SKU before adopting.');
                            $draft->remote_listing_id = $matches[0]['listing_id'];
                            $offer = self::offer($draft);
                            $this->require($offer?->manageable && ($channel !== 'ebay-uk' || $offer->live) && $offer->price_pence == $draft->sent_price
                                && $offer->quantity !== null && $offer->quantity <= $draft->sent_quantity, 'Confirm offer details first.');
                            $market = explode('-', $channel)[0];
                            DB::table('channel_item_profiles')->where('item_id', $item->id)->update([
                                $market.'_match' => 'link', $market.'_listing_id' => $draft->remote_listing_id, 'updated_at' => now(),
                            ]);
                            $draft->sync_state = 'pending';
                        } else {
                            // Explicit recovery after the operator has checked the seller portal.
                            $this->require(in_array($old, ['sending', 'pending', 'closing'], true), 'No uncertain request to retry.');
                            if (! $draft->remote_listing_id) {
                                $context = app(ChannelPreparation::class)->forItems([$item])[$item->id];
                                $this->require(! $context['matches'][$channel], 'An offer exists. Review it before adopting.');
                            }
                            $draft->sync_state = $old === 'closing' ? 'withdraw' : 'ready';
                        }
                    }
                }
                $draft->sync_issue = null;
                $draft->save();
                $item->record('channel_'.$action, 'approval:'.$draft->id.':'.($product->inventory_version + 1), $before, $actor);
                app(CatalogInventory::class)->project($product, $items->all());
                DB::table('channel_events')->insert([
                    'item_id' => $item->id, 'channel' => $channel, 'action' => $action, 'admin_id' => $actor, 'revision' => $product->inventory_version,
                    'before' => json_encode($before), 'after' => json_encode($item->balance()), 'created_at' => now(),
                ]);

                return true;
            }, 3);
        });
        $this->require($changed === true, 'A sync is already in progress.');
    }

    public static function offer(ChannelListing $draft): ?object
    {
        return DB::table('channel_candidate_offers')->where(['channel' => $draft->channel, 'listing_id' => $draft->remote_listing_id])->first();
    }

    public static function enabled(string $channel): bool
    {
        if (! EbayEnvironment::allows($channel)) {
            return false;
        }
        if (in_array($channel, ChannelDrafts::MARKETPLACES, true)) {
            return config("marketplaces.catalogue.$channel.write") === true && config("marketplaces.catalogue.$channel.read") === true
                && app(MarketplaceOrderSync::class)->fresh($channel);
        }
        $connections = app(ChannelConnections::class);

        return config('google_channels.merchant_enabled') === true && strlen((string) config('google_channels.feed_password')) >= 32
            && $connections->status('google-shopping')['status'] === 'verified' && $connections->status($channel)['status'] === 'verified';
    }

    private function verify(string $channel): void
    {
        $this->require(self::enabled($channel), in_array($channel, ChannelDrafts::MARKETPLACES, true)
            ? 'Check the seller account, enable listing sync and reconcile seller orders first.'
            : 'Check the Google accounts and configure the Merchant Center feed first.');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['listing' => $message]);
        }
    }
}
