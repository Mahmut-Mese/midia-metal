<?php

namespace App\Channels;

use App\Models\CatalogItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/** Durable order receipts and one replaceable stock update per approved offer. */
final class StockSync
{
    public static function changed(CatalogItem $item, ?string $only = null): void
    {
        foreach (ChannelDrafts::MARKETPLACES as $channel) {
            if (($only !== null && $channel !== $only) || ! self::writable($channel)) {
                continue;
            }
            $account = ChannelApproval::account($channel);
            $id = $item->channelDrafts()->where(['channel' => $channel, 'shared_stock' => true, 'approved_account' => $account])
                ->whereNotNull('approved_at')->whereNotNull('remote_listing_id')
                ->whereIn('sync_state', ['ready', 'synced', 'pending', 'sending'])->value('id');
            if ($id !== null) {
                DB::table('stock_sync_events')->upsert([
                    'event_key' => hash('sha256', "stock|$account|$id"), 'generation' => (string) Str::uuid(),
                    'kind' => 'stock', 'channel' => $channel, 'account' => $account,
                    'reference' => (string) $id, 'due_at' => now(), 'attempts' => 0,
                ], ['event_key'], ['generation', 'attempts', 'due_at']);
                self::wake();
            }
        }
    }

    public static function writable(string $channel): bool
    {
        return in_array($channel, ChannelDrafts::MARKETPLACES, true) && EbayEnvironment::allows($channel)
            && config("order_sync.$channel") === true && config("marketplaces.catalogue.$channel.read") === true
            && config("marketplaces.catalogue.$channel.write") === true;
    }

    /** Persist before acknowledging the webhook. A retry must not reset a completed receipt. */
    public static function receive(string $channel, string $notification, string $order): void
    {
        $account = ChannelApproval::account($channel);
        DB::table('stock_sync_events')->upsert([
            'event_key' => hash('sha256', "order|$account|$notification"), 'generation' => (string) Str::uuid(),
            'kind' => 'order', 'channel' => $channel, 'account' => $account, 'reference' => $order, 'due_at' => now(),
        ], ['event_key'], ['event_key']);
        self::wake();
    }

    private static function wake(): void
    {
        // Never do remote I/O under an inventory lock or delay the checkout response.
        DB::afterCommit(static function () {
            defer(fn () => app(self::class)->drain(), 'midia-stock-sync', true);
        });
    }

    public function drain(): void
    {
        Cache::lock('channels:stock-sync', 300)->get(function () {
            $start = hrtime(true);
            DB::table('stock_sync_events')->where('completed_at', '<', now()->subDays(14))->delete();
            // Read the second batch after importing the orders. It includes the resulting quantity changes.
            foreach (['order', 'stock'] as $kind) {
                $batch = DB::table('stock_sync_events')->where('kind', $kind)->whereNull('completed_at')
                    ->where('due_at', '<=', now())->orderBy('due_at')->limit(25)->get();
                foreach ($batch as $event) {
                    if (hrtime(true) - $start > 20_000_000_000) {
                        return;
                    }
                    $row = DB::table('stock_sync_events')->where('event_key', $event->event_key)
                        ->where('generation', $event->generation)->whereNull('completed_at');
                    if (! $row->exists()) {
                        continue;
                    }
                    try {
                        $ok = $event->account === ChannelApproval::account($event->channel)
                            && ($kind === 'order'
                                ? app(MarketplaceOrderSync::class)->one($event->channel, $event->reference)
                                : app(SellerCatalogue::class)->stock($event->channel, (int) $event->reference));
                    } catch (Throwable) {
                        $ok = false;
                    }
                    // A concurrent commit changes the generation, leaving the newer work intact.
                    if ($ok) {
                        if ($kind === 'order') {
                            $row->update(['completed_at' => now()]);
                        } else {
                            $row->delete();
                        }
                    } else {
                        $row->update(['attempts' => $event->attempts + 1,
                            'due_at' => now()->addSeconds(min(900, 10 * 2 ** min(7, $event->attempts)))]);
                        if (in_array($event->attempts, [2, 9, 99], true)) {
                            Log::warning('Marketplace sync delayed. Review account and seller stock.', ['channel' => $event->channel, 'kind' => $kind]);
                        }
                    }
                }
            }
        });
    }
}
