<?php

namespace App\Shipping;

use RuntimeException;

/** Owner-approved tariff. All source amounts are integer pence excluding VAT. */
class PalletwaysPricebook
{
    private ?array $data = null;

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'book' => $this->book(),
            'enabled' => config('services.shipping.carriers.palletways.pricebook_enabled', false),
            'fuel' => app(PalletwaysFuelPolicy::class)->current(),
            'packing' => config('services.shipping.carriers.palletways.packaging'),
        ], JSON_THROW_ON_ERROR));
    }

    public function quote(array $address, array $parcels): array
    {
        if (! config('services.shipping.carriers.palletways.pricebook_enabled', false)) {
            throw new RuntimeException('The approved Palletways pricebook is not enabled. Please contact us for a delivery quote.');
        }
        $zone = $this->zone($address);
        $pallets = $this->classify($parcels);
        $book = $this->book();
        $fuelPolicy = app(PalletwaysFuelPolicy::class)->current();
        $options = [];
        foreach (['economy' => 'B', 'premium' => 'A'] as $service => $code) {
            $base = 0;
            foreach ($pallets as $pallet) {
                $amount = $book['rates'][$zone][$pallet['type']][$service] ?? null;
                if (! is_int($amount) || $amount <= 0) {
                    throw new RuntimeException('This pallet needs a delivery quote.');
                }
                $base += $amount;
            }
            $tailLift = count($pallets) * $book['tail_lift_pence_per_pallet'];
            $fuelBasis = match ($fuelPolicy['basis']) {
                'base_carriage' => $base,
                'carriage_and_tail_lift' => $base + $tailLift,
                'included', 'none' => 0,
            };
            $fuelPercent = $fuelPolicy['percent'] ?? 0.0;
            $fuel = (int) round($fuelBasis * $fuelPercent / 100);
            $net = $base + $tailLift + $fuel;
            $vat = (int) round($net * 0.2);
            $options[] = [
                'provider' => 'palletways', 'carrier' => 'Palletways',
                'service' => ucfirst($service).' pallet delivery (tail-lift included)',
                'service_code' => $code, 'surcharge_code' => $code,
                'rate' => ($net + $vat) / 100, 'currency' => 'GBP',
                'net_rate' => $net / 100, 'vat_rate' => 20, 'vat_amount' => $vat / 100,
                'price_source' => 'approved_pricebook', 'pricebook_version' => $book['version'],
                'pricing_fingerprint' => $this->fingerprint(), 'zone' => $zone,
                'fuel_terms' => array_diff_key($fuelPolicy, ['evidence_fingerprint' => true]),
                'price_breakdown' => [
                    'base_rate' => $base / 100, 'tail_lift' => $tailLift / 100,
                    'fuel_percent' => $fuelPercent, 'fuel' => $fuel / 100,
                    'fuel_policy' => match ($fuelPolicy['mode']) {
                        'tariff_only' => 'tariff_only',
                        'included' => 'included_in_tariff',
                        'percentage' => 'confirmed_carrier_percentage',
                    },
                    'fuel_basis' => $fuelPolicy['basis'],
                    'fuel_basis_amount' => $fuelBasis / 100,
                ],
                'tail_lift' => true, 'pallets' => $pallets, 'parcels' => $parcels,
                'delivery_days' => null, 'estimated_delivery_date' => null,
                'is_premium' => $service === 'premium',
                'delivery_notes' => 'Kerbside delivery with tail-lift. A level, hard surface and clear vehicle access are required. Delivery timing is confirmed after dispatch.',
            ];
        }

        return $options;
    }

    public function zone(array $address): int
    {
        $country = strtoupper(trim((string) ($address['country'] ?? 'GB')));
        $postcode = preg_replace('/\s+/', '', strtoupper(trim((string) ($address['postcode'] ?? ''))));
        if (! in_array($country, ['GB', 'UK', 'UNITED KINGDOM'], true)
            || ! preg_match('/^([A-Z]{1,2})([0-9]{1,2})([A-Z]?)[0-9][ABD-HJLNP-UW-Z]{2}$/', $postcode, $parts)) {
            throw new RuntimeException('Enter a complete UK postcode for pallet delivery.');
        }
        $book = $this->book();
        $district = $parts[2].$parts[3];
        if (in_array($parts[1].$parts[2], $book['manual_quote_districts'], true)) {
            throw new RuntimeException('Please contact us for a pallet delivery quote to this postcode.');
        }
        $zones = [];
        foreach ($book['zone_rules'] as $rule) {
            if ($rule['area'] !== $parts[1] || in_array($district, $rule['exclude'], true)) {
                continue;
            }
            $matches = ($rule['ranges'] === [] && $rule['districts'] === []) || in_array($district, $rule['districts'], true);
            foreach ($rule['ranges'] as [$from, $to]) {
                $matches = $matches || ((int) $parts[2] >= $from && (int) $parts[2] <= $to);
            }
            if ($matches) {
                $zones[] = $rule['zone'];
            }
        }
        $zones = array_values(array_unique($zones));
        if (count($zones) !== 1 || in_array($zones[0], $book['manual_quote_zones'], true)) {
            throw new RuntimeException('Please contact us for a pallet delivery quote to this postcode.');
        }

        return $zones[0];
    }

    /** Classify fully packed pallets, including pallet tare and height. */
    public function classify(array $parcels): array
    {
        if ($parcels === []) {
            throw new RuntimeException('A packed pallet plan is required for Palletways.');
        }
        $pallets = [];
        $references = [];
        foreach ($parcels as $parcel) {
            $reference = (string) ($parcel['reference'] ?? '');
            if (($parcel['carrier'] ?? '') !== 'palletways' || ($parcel['distance_unit'] ?? '') !== 'cm'
                || ($parcel['mass_unit'] ?? '') !== 'kg' || $reference === '' || isset($references[$reference])) {
                throw new RuntimeException('Palletways requires a distinct pallet plan in centimetres and kilograms.');
            }
            $references[$reference] = true;
            $measurements = [];
            foreach (['length', 'width', 'height', 'weight'] as $field) {
                $value = $parcel[$field] ?? null;
                if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value <= 0) {
                    throw new RuntimeException('Complete packed dimensions and weight are required for pallet delivery.');
                }
                $measurements[$field] = (float) $value;
            }
            $base = [$measurements['length'], $measurements['width']];
            rsort($base, SORT_NUMERIC);
            $type = null;
            foreach ($this->book()['pallet_classes'] as $code => $limits) {
                if ($base[0] <= $limits['length_cm'] && $base[1] <= $limits['width_cm']
                    && $measurements['height'] <= $limits['height_cm'] && $measurements['weight'] <= $limits['weight_kg']) {
                    $type = $code;
                    break;
                }
            }
            if ($type === null || $measurements['weight'] > 750) {
                throw new RuntimeException('This item exceeds the Palletways online pallet limits (120 × 120 × 220 cm and 750 kg). Please contact us for a delivery quote.');
            }
            $pallets[] = ['parcel_reference' => $reference, 'type' => $type, 'weight_kg' => $measurements['weight']];
        }
        // The current API specifies 750 kg for a tail-lift consignment, not just
        // one billing unit. Do not combine multiple pallets beyond that limit.
        if (array_sum(array_column($pallets, 'weight_kg')) > 750) {
            throw new RuntimeException('Pallet deliveries over 750 kg in total need a delivery quote.');
        }

        return $pallets;
    }

    private function book(): array
    {
        return $this->data ??= json_decode(file_get_contents(resource_path('shipping/palletways/v4-j25.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
