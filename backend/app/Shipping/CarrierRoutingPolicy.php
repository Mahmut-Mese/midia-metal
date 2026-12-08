<?php

namespace App\Shipping;

/** Routes fully packed parcels, including padding and packaging weight. */
class CarrierRoutingPolicy
{
    public function route(array $parcel, bool $isDividerBar, string $shippingClass = 'standard'): string
    {
        if ($isDividerBar) {
            if (! $this->accepts('fedex', $parcel)) {
                throw new ShippingQuoteException('fedex_parcel_limits_exceeded', 'A divider bar exceeds the FedEx parcel limits. Please contact us for a delivery quote.', 'fedex');
            }

            return 'fedex';
        }

        return $shippingClass === 'freight' || ! $this->accepts('dpd', $parcel)
            ? 'palletways'
            : 'dpd';
    }

    public function accepts(string $carrier, array $parcel): bool
    {
        $defaults = match ($carrier) {
            'dpd' => ['max_weight_kg' => 30, 'max_dimensions_cm' => [100, 70, 60]],
            'fedex' => ['max_weight_kg' => 68, 'max_length_cm' => 274, 'max_length_plus_girth_cm' => 330],
            default => [],
        };
        $limits = array_replace($defaults, (array) config('services.shipping.carriers.'.$carrier.'.limits', []));
        $dimensions = [(float) ($parcel['length'] ?? 0), (float) ($parcel['width'] ?? 0), (float) ($parcel['height'] ?? 0)];
        $weight = (float) ($parcel['weight'] ?? 0);
        if ($weight <= 0 || ! is_finite($weight) || min($dimensions) <= 0 || count(array_filter($dimensions, 'is_finite')) !== 3) {
            return false;
        }

        $longest = max($dimensions);
        if (! empty($limits['max_dimensions_cm'])) {
            $sortedDimensions = $dimensions;
            $maximumDimensions = array_map('floatval', $limits['max_dimensions_cm']);
            rsort($sortedDimensions);
            rsort($maximumDimensions);
            foreach ($sortedDimensions as $index => $dimension) {
                if (isset($maximumDimensions[$index]) && $dimension > $maximumDimensions[$index]) {
                    return false;
                }
            }
        }
        $measurements = [
            'max_weight_kg' => $weight,
            'max_length_cm' => $longest,
            'max_length_plus_girth_cm' => $longest + 2 * (array_sum($dimensions) - $longest),
            'max_dimension_sum_cm' => array_sum($dimensions),
        ];
        foreach ($measurements as $key => $value) {
            if (isset($limits[$key]) && (float) $limits[$key] > 0 && round($value, 3) > (float) $limits[$key]) {
                return false;
            }
        }

        return true;
    }
}
