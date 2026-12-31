<?php

namespace App\Channels;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MarketplaceOrderSync
{
    public function __construct(
        private ChannelConnections $connections,
        private MarketplaceOrderFeed $feed,
        private MarketplaceOrderImport $import,
    ) {}

    public function enabled(string $channel): bool
    {
        return in_array($channel, ChannelDrafts::MARKETPLACES, true)
            && EbayEnvironment::allows($channel) && config("order_sync.$channel") === true;
    }

    private function verified(string $channel): bool
    {
        return $this->enabled($channel) && $this->connections->status($channel)['status'] === 'verified';
    }

    /** Stock increases require a completed order window and no outstanding stock discrepancies. */
    public function fresh(string $channel): bool
    {
        return $this->verified($channel)
            && DB::table('marketplace_order_syncs')->where(['channel' => $channel, 'stream' => 'orders',
                'account' => ChannelApproval::account($channel), 'complete' => true])
                ->where('completed_through', '>=', now('UTC')->subMinutes(15))->exists()
            && ! Order::where('order_channel', $channel)
                ->whereIn('channel_exception', ['allocation_required', 'order_changed'])->exists();
    }

    /** A notification is a hint. Read the order from the seller API without moving the polling window. */
    public function one(string $channel, string $id): bool
    {
        if (! $this->verified($channel) || ! preg_match($channel === 'amazon-uk'
            ? '/^\d{3}-\d{7}-\d{7}$/D' : '/^\d{2}-\d{5}-\d{5}$/D', $id)) {
            return false;
        }

        return Cache::lock('catalogue:'.$channel, 300)->get(function () use ($channel, $id) {
            if (DB::table('marketplace_order_syncs')->where('channel', $channel)->where('account', '!=', ChannelApproval::account($channel))->exists()) {
                return false;
            }
            $http = MarketplaceClient::authorisedRequest($channel, config("marketplaces.$channel"));
            $amazon = $channel === 'amazon-uk';
            $response = $amazon
                ? $http->get(MarketplaceClient::AMAZON.'/orders/2026-01-01/orders/'.$id, ['includedData' => 'FULFILLMENT,CANCELLATION,PROCEEDS'])
                : $http->get(EbayEnvironment::orders().'/'.$id);
            $row = $amazon ? $response->json('order') : $response->json();
            if (! $response->ok() || $response->json('errors') || $response->json('warnings') || ($row['orderId'] ?? null) !== $id) {
                return false;
            }
            $order = $this->feed->order($channel, $row);
            if ($order === null) {
                return false;
            }
            $this->import->apply($order);

            return true;
        });
    }

    public function run(string $channel): string
    {
        if (! $this->verified($channel)) {
            throw new RuntimeException('Account verification required.');
        }

        return Cache::lock('catalogue:'.$channel, 300)->block(1, function () use ($channel) {
            $account = ChannelApproval::account($channel);
            if (DB::table('marketplace_order_syncs')->where('channel', $channel)->where('account', '!=', $account)->exists()) {
                throw new RuntimeException('Reconcile prior seller stock before switching accounts.');
            }
            $this->import->retry($channel);
            $http = null;
            $done = $this->advance($channel, 'orders', $http);
            if ($done && $channel === 'amazon-uk') {
                $done = $this->advance($channel, 'refunds', $http);
            }
            $review = Order::where('order_channel', $channel)->whereNotNull('channel_exception')->count();

            return ($done ? 'completed' : 'more pages pending').", $review for review";
        });
    }

    /** One bounded page per run. Persist the exact original window until the final page. */
    private function advance(string $channel, string $stream, ?PendingRequest &$http): bool
    {
        $account = ChannelApproval::account($channel);
        $key = compact('channel', 'stream');
        $table = DB::table('marketplace_order_syncs')->where($key);
        $cursor = $table->first();
        if ($cursor && $cursor->account !== $account) {
            throw new RuntimeException('Reconcile prior seller stock before switching accounts.');
        }
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $to = $now->subMinutes(3);
        $next = null;
        if ($cursor && ! $cursor->complete) {
            $from = CarbonImmutable::parse($cursor->window_start, 'UTC');
            $to = CarbonImmutable::parse($cursor->window_end, 'UTC');
            if ($cursor->continuation && CarbonImmutable::parse($cursor->updated_at, 'UTC')->gt($now->subHours(23))) {
                $next = Crypt::decryptString($cursor->continuation);
            }
        } else {
            $since = $cursor ? CarbonImmutable::parse($cursor->completed_through, 'UTC') : $to->subDay();
            // Amazon finance events may lag their posting timestamp by up to 48 hours.
            $from = $stream === 'refunds' ? $since->subDays(3) : $since->subMinutes(5);
            $to = $to->min($since->addDay());
        }
        DB::table('marketplace_order_syncs')->updateOrInsert($key, [
            'account' => $account, 'window_start' => $from, 'window_end' => $to, 'complete' => false,
            ...($cursor ? [] : ['created_at' => now(), 'updated_at' => now()]),
        ]);

        $http ??= MarketplaceClient::authorisedRequest($channel, config("marketplaces.$channel"));
        [$rows, $continuation] = $this->feed->page(clone $http, $channel, $stream, $from, $to, $next);
        foreach ($rows as $row) {
            if ($stream === 'refunds') {
                if ($refund = $this->feed->refund($row)) {
                    $this->import->refund($refund);
                }
            } elseif ($order = $this->feed->order($channel, $row)) {
                $this->import->apply($order);
            }
        }
        $done = $continuation === null;
        $table->update(['continuation' => $done ? null : Crypt::encryptString($continuation), 'complete' => $done,
            'updated_at' => now(), ...($done ? ['completed_through' => $to] : [])]);

        return $done;
    }
}
