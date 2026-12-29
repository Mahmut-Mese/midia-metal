<?php

namespace App\Console\Commands;

use App\Channels\GoogleAds;
use Illuminate\Console\Command;
use Throwable;

final class GoogleCampaign extends Command
{
    protected $signature = 'channels:google-campaign {id} {action : pause or enable} {--confirm= : Repeat the customer ID and campaign ID, separated by /} {--allow-spend}';

    protected $description = 'Pause or enable one existing Standard Shopping campaign. Enabling can spend money.';

    public function handle(GoogleAds $ads): int
    {
        $id = $this->argument('id');
        $action = $this->argument('action');
        if (! in_array($action, ['pause', 'enable'], true) || ($action === 'enable' && ! $this->option('allow-spend'))
            || $this->option('confirm') !== config('marketplaces.google-ads.customer_id').'/'.$id) {
            $this->error('Confirm the customer and campaign IDs. Enabling requires --allow-spend.');

            return self::INVALID;
        }
        try {
            if ($ads->setCampaign($id, $action === 'pause' ? 'PAUSED' : 'ENABLED')) {
                $this->info('Campaign status confirmed.');

                return self::SUCCESS;
            }
        } catch (Throwable) {
            // Do not display raw provider errors.
        }
        $this->error('Campaign change unconfirmed. Check the account before retrying.');

        return self::FAILURE;
    }
}
