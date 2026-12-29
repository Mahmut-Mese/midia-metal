<?php

namespace App\Console\Commands;

use App\Channels\ChannelDrafts;
use App\Channels\MarketplaceOrderSync;
use Illuminate\Console\Command;
use Throwable;

final class SyncMarketplaceOrders extends Command
{
    protected $signature = 'channels:sync-orders {channel? : amazon-uk or ebay-uk}';

    protected $description = 'Read UK seller order changes, reserve allocated units and reconcile cancellations and refunds';

    public function handle(MarketplaceOrderSync $sync): int
    {
        $channel = $this->argument('channel');
        if ($channel !== null && ! in_array($channel, ChannelDrafts::MARKETPLACES, true)) {
            $this->error('Choose amazon-uk or ebay-uk.');

            return self::INVALID;
        }

        $failed = false;
        foreach ($channel ? [$channel] : ChannelDrafts::MARKETPLACES as $name) {
            if (! $sync->enabled($name)) {
                $this->line("$name disabled");

                continue;
            }
            try {
                $this->line("$name ".$sync->run($name));
            } catch (Throwable) {
                // Transport and provider exceptions may contain OAuth, buyer or order data.
                $this->error("$name import incomplete. Check account access, permissions and seller orders.");
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
