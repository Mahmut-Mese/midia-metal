<?php

namespace App\Console\Commands;

use App\Channels\ChannelDrafts;
use App\Channels\SellerCatalogue;
use Illuminate\Console\Command;
use Throwable;

class SyncSellerCatalogue extends Command
{
    protected $signature = 'channels:sync-listings {channel?} {--read-only : Refresh offers without publishing}';

    protected $description = 'Refresh seller offers and sync explicitly approved Amazon UK and eBay UK items';

    public function handle(SellerCatalogue $catalogue): int
    {
        $channel = $this->argument('channel');
        if ($channel !== null && ! in_array($channel, ChannelDrafts::MARKETPLACES, true)) {
            return self::INVALID;
        }
        $result = self::SUCCESS;
        foreach ($channel ? [$channel] : ChannelDrafts::MARKETPLACES as $destination) {
            try {
                $this->info($destination.' '.$catalogue->run($destination, $this->option('read-only')));
            } catch (Throwable) {
                $this->error($destination.' sync incomplete. Review the seller portal and channel status.');
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
