<?php

namespace App\Console\Commands;

use App\Shipping\DpdGateway;
use App\Shipping\PalletwaysGateway;
use App\Shipping\ParcelBuilder;
use Illuminate\Console\Command;
use Throwable;

class CheckCarrierAccount extends Command
{
    protected $signature = 'shipping:check-carrier {carrier : dpd or palletways}
        {--postcode= : Destination postcode} {--country=GB : Destination country}
        {--product= : Product ID for a parcel/service or Palletways pricebook check}
        {--manifest= : Local depot-provided JSON file to validate with commit=false}';

    protected $description = 'Check DPD or Palletways account access without booking shipments or exposing credentials';

    public function handle(DpdGateway $dpd, PalletwaysGateway $palletways, ParcelBuilder $builder): int
    {
        $carrier = $this->argument('carrier');
        if (! in_array($carrier, ['dpd', 'palletways'], true) || ! trim((string) $this->option('postcode'))) {
            $this->error('Choose dpd or palletways and supply --postcode.');

            return self::INVALID;
        }
        try {
            $destination = ['postcode' => $this->option('postcode'), 'country' => $this->option('country')];
            if ($carrier === 'dpd') {
                if (! ctype_digit((string) $this->option('product')) || $this->option('manifest')) {
                    $this->error('DPD needs --product with a product ID. --manifest is only supported for Palletways.');

                    return self::INVALID;
                }
                $plan = $builder->buildForCheckoutItems([['product_id' => (int) $this->option('product'), 'quantity' => 1]]);
                $options = $dpd->quote($destination, [], $plan);
                foreach ($options as $option) {
                    $this->info('DPD account and approved pricebook verified: '.$option['service'].' — GBP '.number_format($option['rate'], 2).' delivery charge.');
                }
            } else {
                $palletways->availableServices($destination);
                $this->info('Palletways account access verified.');
                if ($productId = $this->option('product')) {
                    if (! ctype_digit((string) $productId)) {
                        throw new \RuntimeException('Supply a numeric product ID.');
                    }
                    $plan = $builder->buildForCheckoutItems([['product_id' => (int) $productId, 'quantity' => 1]]);
                    $options = $palletways->quote($destination, [], $plan);
                    $this->info('Approved pricebook verified: '.count($options).' available services. No consignment was created.');
                }
                if ($path = $this->option('manifest')) {
                    if (! is_file($path) || ! is_readable($path) || filesize($path) > 1048576) {
                        throw new \RuntimeException('The manifest must be a readable local JSON file no larger than 1 MB.');
                    }
                    $manifest = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    if (! is_array($manifest)) {
                        throw new \RuntimeException('The manifest must be a JSON object.');
                    }
                    $palletways->validateManifest($manifest);
                    $this->info('Manifest validation confirmed; commit=false. No consignment was created.');
                }
            }
            $this->warn('Prices use the approved merchant pricebook. Account checks never create consignments.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Gateway errors are sanitized; never print the raw HTTP request,
            // manifest, credential values, or chained transport errors.
            $this->error($exception instanceof \RuntimeException ? $exception->getMessage() : 'The carrier check failed. Check the input and account configuration.');

            return self::FAILURE;
        }
    }
}
