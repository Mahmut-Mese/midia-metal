<?php

namespace App\Console\Commands;

use App\Channels\ChannelConnections;
use App\Channels\ChannelDrafts;
use Illuminate\Console\Command;

class CheckChannelAccounts extends Command
{
    protected $signature = 'channels:check-accounts {channel? : amazon-uk, ebay-uk, google-shopping or google-ads}
                            {--status : Only report configuration and cached results}';

    protected $description = 'Verify the configured sales accounts without publishing, importing orders or changing ads';

    public function handle(ChannelConnections $connections): int
    {
        $channel = $this->argument('channel');
        if ($channel !== null && ! in_array($channel, ChannelDrafts::DESTINATIONS, true)) {
            $this->error('Choose amazon-uk, ebay-uk, google-shopping or google-ads.');

            return self::INVALID;
        }
        $success = true;
        foreach ($channel === null ? ChannelDrafts::DESTINATIONS : [$channel] as $destination) {
            $result = $this->option('status') ? $connections->status($destination) : $connections->check($destination);
            $this->line($destination.'  '.$result['status'].($result['checked_at'] ? '  '.$result['checked_at'] : ''));
            $success = $success && $result['status'] === 'verified';
        }

        return $this->option('status') || $success ? self::SUCCESS : self::FAILURE;
    }
}
