<?php

namespace App\Console\Commands;

use App\Channels\ChannelApproval;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManageListing extends Command
{
    protected $signature = 'channels:listing {action : approve, withdraw, release, adopt or retry} {channel} {sku} {--confirm : Authorise this action on this exact item}';

    protected $description = 'Manage publishing approval for one saved SKU. Check the seller portal before releasing or retrying.';

    public function handle(ChannelApproval $approval): int
    {
        if (! $this->option('confirm')) {
            $this->error('Review the SKU, price, stock, account and open orders first. Add --confirm to proceed.');

            return self::INVALID;
        }
        try {
            $approval->change($this->argument('channel'), $this->argument('sku'), $this->argument('action'));
            $this->info('Decision recorded. Check the next sync for the provider result.');

            return self::SUCCESS;
        } catch (ValidationException $error) {
            $this->error($error->getMessage());
        } catch (Throwable) {
            $this->error('Could not update this draft. Check the exact SKU, account, available stock and approval status.');
        }

        return self::FAILURE;
    }
}
