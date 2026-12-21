<?php

namespace App\Console\Commands;

use App\Shipping\DpdGateway;
use App\Shipping\PalletwaysGateway;
use App\Shipping\ParcelBuilder;
use App\Shipping\ShippingQuoteException;
use App\Shipping\TuffnellsGateway;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Throwable;

class CheckCarrierAccount extends Command
{
    protected $signature = 'shipping:check-carrier {carrier : dpd, tuffnells or palletways}
        {--postcode= : Destination postcode} {--country=GB : Destination country}
        {--product= : Product ID for a parcel/service or Palletways pricebook check}
        {--quantities= : Compare Tuffnells quotes for quantities such as 1,5,10,25,50}
        {--manifest= : Local depot-provided JSON file to validate with commit=false}';

    protected $description = 'Check carrier pricing or account access without booking shipments or exposing credentials';

    public function handle(DpdGateway $dpd, PalletwaysGateway $palletways, ParcelBuilder $builder, TuffnellsGateway $tuffnells): int
    {
        $carrier = $this->argument('carrier');
        if (! in_array($carrier, ['dpd', 'palletways', 'tuffnells'], true) || ! trim((string) $this->option('postcode'))) {
            $this->error('Choose dpd, tuffnells or palletways and supply --postcode.');

            return self::INVALID;
        }
        if ($carrier !== 'tuffnells' && $this->input->hasParameterOption('--quantities')) {
            $this->error('Only Tuffnells supports --quantities.');

            return self::INVALID;
        }
        try {
            $destination = ['postcode' => $this->option('postcode'), 'country' => $this->option('country')];
            if ($carrier === 'tuffnells') {
                if (! ctype_digit((string) $this->option('product')) || $this->option('manifest')) {
                    $this->error('Supply --product with the ID of a long parcel product and omit --manifest.');

                    return self::INVALID;
                }

                return $this->checkTuffnells($builder, $tuffnells, $destination);
            }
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
        } catch (QueryException) {
            $this->error('Could not load the product. Check the database connection.');

            return self::FAILURE;
        } catch (Throwable $exception) {
            // Gateway errors are sanitized; never print the raw HTTP request,
            // manifest, credential values, or chained transport errors.
            $this->error($exception instanceof \RuntimeException ? $exception->getMessage() : 'The carrier check failed. Check the input and account configuration.');

            return self::FAILURE;
        }
    }

    private function checkTuffnells(ParcelBuilder $builder, TuffnellsGateway $gateway, array $destination): int
    {
        $compare = $this->input->hasParameterOption('--quantities');
        $quantities = $compare ? array_map('trim', explode(',', (string) $this->option('quantities'))) : ['1'];
        foreach ($quantities as $quantity) {
            if (! preg_match('/^[1-9][0-9]{0,2}$/D', $quantity)) {
                $this->error('Supply comma-separated quantities between 1 and 999.');

                return self::INVALID;
            }
        }
        $quantities = array_unique(array_map('intval', $quantities));
        sort($quantities);
        $rows = [];
        $single = null;
        $failed = false;
        foreach ($quantities as $quantity) {
            try {
                $plan = $builder->buildForCheckoutItems([['product_id' => (int) $this->option('product'), 'quantity' => $quantity]]);
                $option = $gateway->quote($destination, [], $plan)[0];
            } catch (ShippingQuoteException $exception) {
                $this->error("Qty {$quantity} — ".$exception->getMessage());
                $failed = true;

                continue;
            }

            $gross = $option['total_pence'];
            if (! $compare) {
                $this->info(sprintf('Tuffnells Standard: GBP %.2f net, GBP %.2f including VAT. No consignment was created.',
                    $option['rate'], $gross / 100));

                return self::SUCCESS;
            }
            if ($quantity === 1) {
                $single = $gross;
            }
            $packing = array_map(static fn (array $item) => sprintf('%d x %dx%dx%d, %s',
                $item['quantity'], $item['lengthCm'], $item['widthCm'], $item['heightCm'], $item['weightKg']
            ), $gateway->consignmentItems($option['parcels']));
            $rows[] = [
                $quantity, implode("\n", $packing), sprintf('%.2f', $option['rate']), sprintf('%.2f', $gross / 100),
                sprintf('%.2f', $gross / (100 * $quantity)),
                $single && $quantity > 1 ? sprintf('%.1f%%', 100 * (1 - $gross / ($quantity * $single))) : '-',
            ];
        }
        if ($rows) {
            $this->info('Tuffnells Standard in GBP. No consignment was created.');
            $this->table(['Qty', 'Parcels x cm, kg each', 'Net', 'Inc VAT', 'Per unit', 'Saving'], $rows);
            $this->line('Per unit includes VAT. Savings compare with shipping each unit separately.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
