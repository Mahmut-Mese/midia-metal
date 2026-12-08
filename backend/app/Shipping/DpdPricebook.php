<?php

namespace App\Shipping;

use Throwable;

/** Agreed boxed-parcel tariffs. The gateway checks carrier availability. */
class DpdPricebook
{
    private ?array $data = null;

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'book' => $this->book(),
            'enabled' => config('services.shipping.carriers.dpd.pricebook_enabled', true),
            'fuel_basis_points' => $this->fuelBasisPoints(),
            'service_code' => trim((string) config('services.shipping.carriers.dpd.service_code')),
            'saturday_service_code' => trim((string) config('services.shipping.carriers.dpd.saturday_service_code')),
            'calculation_policy' => 'boxed-mainland-transport-fuel-whole-kg-vat20-v1',
        ], JSON_THROW_ON_ERROR));
    }

    public function price(array $address, array $parcels, string $service = 'weekday'): array
    {
        if (! config('services.shipping.carriers.dpd.pricebook_enabled', true)) {
            throw new ShippingQuoteException('dpd_pricebook_disabled', 'DPD delivery pricing has been disabled. Please contact us for a delivery quote.', 'dpd');
        }
        $this->validateDestination($address);
        if ($parcels === [] || count($parcels) > 99) {
            throw new ShippingQuoteException('dpd_parcel_count_invalid', 'DPD requires between 1 and 99 parcels per shipment. Please contact us for a delivery quote.', 'dpd');
        }
        $weightGrams = 0;
        foreach ($parcels as $parcel) {
            if (($parcel['carrier'] ?? '') !== 'dpd'
                || ($parcel['distance_unit'] ?? '') !== 'cm' || ($parcel['mass_unit'] ?? '') !== 'kg'
                || ! app(CarrierRoutingPolicy::class)->accepts('dpd', $parcel)) {
                throw new ShippingQuoteException('dpd_parcel_limits_exceeded', 'A packed parcel exceeds the DPD delivery limits or has incomplete measurements. Please contact us for a delivery quote.', 'dpd');
            }
            $sides = array_map('floatval', [$parcel['length'], $parcel['width'], $parcel['height']]);
            rsort($sides);
            // The proposal adds special-handling charges beyond this envelope.
            // Do not quote the ordinary boxed-parcel price for such goods.
            if ($sides[0] > 100 || $sides[0] + 2 * ($sides[1] + $sides[2]) > 230
                || ! empty($parcel['non_compatible'])) {
                throw new ShippingQuoteException('dpd_special_handling_required', 'This parcel needs DPD special handling or an oversize surcharge. Please contact us for a delivery quote.', 'dpd');
            }
            $weightGrams += (int) round((float) $parcel['weight'] * 1000);
        }

        $book = $this->book();
        $tariff = $book['services'][$service] ?? null;
        if ($tariff === null) {
            throw new ShippingQuoteException('dpd_service_unavailable', 'This DPD service has no agreed checkout price. Please contact us for a delivery quote.', 'dpd');
        }
        // Apply the consignment allowance once to the combined packed weight.
        $extraGrams = max(0, $weightGrams - $tariff['included_weight_grams']);
        $extraKg = intdiv($extraGrams + 999, 1000);
        $weightCharge = $extraKg * $tariff['additional_pence_per_kg'];
        $transport = $tariff['base_pence_per_consignment'] + $weightCharge;
        $fuelBps = $this->fuelBasisPoints();
        $fuel = intdiv($transport * $fuelBps + 5000, 10000);
        $carriage = count($parcels) * $book['carriage_pence_per_parcel'];
        $net = $transport + $fuel + $carriage;
        $vat = intdiv($net * 20 + 50, 100);

        return [
            'rate' => ($net + $vat) / 100, 'currency' => 'GBP',
            'net_rate' => $net / 100, 'vat_rate' => 20, 'vat_amount' => $vat / 100,
            'price_source' => 'approved_pricebook', 'pricebook_version' => $book['version'],
            'dpd_tariff_service' => $service,
            'pricing_fingerprint' => $this->fingerprint(),
            'price_breakdown' => [
                'base_rate' => $tariff['base_pence_per_consignment'] / 100,
                'total_weight_kg' => $weightGrams / 1000, 'additional_weight_kg' => $extraKg,
                'additional_weight_charge' => $weightCharge / 100,
                'fuel_percent' => $fuelBps / 100, 'fuel_basis' => 'base_transport_and_additional_weight',
                'fuel_basis_amount' => $transport / 100, 'fuel' => $fuel / 100,
                'parcel_count' => count($parcels), 'carriage_charge' => $carriage / 100,
            ],
        ];
    }

    private function validateDestination(array $address): void
    {
        $country = strtoupper(trim((string) ($address['country'] ?? 'GB')));
        $postcode = preg_replace('/\s+/', '', strtoupper(trim((string) ($address['postcode'] ?? ''))));
        if (! in_array($country, ['GB', 'UK', 'UNITED KINGDOM', 'GREAT BRITAIN'], true)) {
            throw new ShippingQuoteException('dpd_destination_unsupported', 'The agreed DPD online tariff covers UK mainland delivery only. Please contact us for a delivery quote.', 'dpd');
        }
        if (! preg_match('/^([A-Z]{1,2})([0-9]{1,2})([A-Z]?)[0-9][ABD-HJLNP-UW-Z]{2}$/', $postcode, $parts)) {
            throw new ShippingQuoteException('dpd_postcode_invalid', 'Enter a complete UK postcode for DPD delivery.', 'dpd');
        }
        $area = $parts[1];
        $district = (int) $parts[2];
        if (in_array($area, ['BT', 'GY', 'JE', 'IM', 'HS', 'ZE'], true)
            || ($area === 'PO' && $district >= 30 && $district <= 41)
            || ($area === 'TR' && $district >= 21 && $district <= 25)
            || ($area === 'KA' && in_array($district, [27, 28], true))) {
            throw new ShippingQuoteException('dpd_destination_unsupported', 'This destination needs a separate DPD offshore delivery quote. Please contact us for a delivery quote.', 'dpd');
        }
        // These are potentially affected districts, not a claim that every
        // address is in the zone. Exact address/vehicle exemptions need review.
        if (in_array($area, ['EC', 'WC'], true)
            || ($area === 'W' && in_array($district, [1, 2], true))
            || ($area === 'SW' && $district === 1)
            || ($area === 'SE' && in_array($district, [1, 11], true))
            || (in_array($area, ['E', 'N'], true) && $district === 1)) {
            throw new ShippingQuoteException('dpd_congestion_check_required', 'This postcode needs a check for the DPD London congestion surcharge. Please contact us for a delivery quote.', 'dpd');
        }
    }

    private function fuelBasisPoints(): int
    {
        $value = config('services.shipping.carriers.dpd.fuel_percent');
        if ($value === null) {
            return $this->book()['domestic_fuel_basis_points'];
        }
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > 100
            || abs((float) $value * 100 - round((float) $value * 100)) > 0.000001) {
            throw new ShippingQuoteException('dpd_fuel_invalid', 'The DPD fuel surcharge needs correcting before delivery can be priced. Please contact us for a delivery quote.', 'dpd');
        }

        return (int) round((float) $value * 100);
    }

    private function book(): array
    {
        if ($this->data === null) {
            try {
                $path = resource_path('shipping/dpd/midia-2025-11-04.json');
                $book = is_readable($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
            } catch (Throwable) {
                $book = null;
            }
            if (! is_array($book) || ! is_string($book['version'] ?? null)) {
                throw new ShippingQuoteException('dpd_pricebook_unavailable', 'The agreed DPD delivery tariff could not be loaded. Please contact us for a delivery quote.', 'dpd');
            }
            $tariffFields = ['base_pence_per_consignment', 'included_weight_grams', 'additional_pence_per_kg'];
            foreach (['weekday', 'saturday'] as $service) {
                $this->validateRates($book['services'][$service] ?? [], $tariffFields);
            }
            $this->validateRates($book, ['carriage_pence_per_parcel', 'domestic_fuel_basis_points']);
            $this->data = $book;
        }

        return $this->data;
    }

    private function validateRates(mixed $rates, array $fields): void
    {
        foreach ($fields as $field) {
            if (! is_int($rates[$field] ?? null) || $rates[$field] <= 0) {
                throw new ShippingQuoteException('dpd_pricebook_invalid', 'The DPD delivery tariff needs correcting. Please contact us for a delivery quote.', 'dpd');
            }
        }
    }
}
