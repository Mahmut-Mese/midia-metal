<?php

namespace App\Shipping;

/** Routes fully packed parcels, including padding and packaging weight. */
class CarrierRoutingPolicy
{
    // The agreed DPD Local tariff applies an oversize surcharge above one metre.
    private const DPD_STANDARD_MAX_LENGTH_CM = 100;

    private const DPD_STANDARD_MAX_LENGTH_PLUS_GIRTH_CM = 230;

    public function route(array $parcel, string $shippingClass = 'standard'): string
    {
        if ($shippingClass === 'freight') {
            return 'palletways';
        }

        $longest = max($parcel['length'] ?? 0, $parcel['width'] ?? 0, $parcel['height'] ?? 0);
        if ($longest > $this->limits('dpd')['max_length_cm']) {
            return $this->accepts('tuffnells', $parcel) ? 'tuffnells' : 'palletways';
        }

        return $this->accepts('dpd', $parcel) ? 'dpd' : 'palletways';
    }

    private function limits(string $carrier): array
    {
        $defaults = match ($carrier) {
            'dpd' => ['max_weight_kg' => 30, 'max_dimensions_cm' => [100, 70, 60]],
            'tuffnells' => ['max_weight_kg' => 150, 'max_dimensions_cm' => [650, 300, 300]],
            default => [],
        };
        $limits = array_replace($defaults, (array) config('services.shipping.carriers.'.$carrier.'.limits', []));
        if ($carrier === 'dpd') {
            $longest = self::DPD_STANDARD_MAX_LENGTH_CM;
            if (! empty($limits['max_dimensions_cm'])) {
                $longest = min($longest, max($limits['max_dimensions_cm']));
            }
            if (($limits['max_length_cm'] ?? 0) > 0) {
                $longest = min($longest, $limits['max_length_cm']);
            }
            $limits['max_length_cm'] = $longest;
        }

        return $limits;
    }

    public function tuffnellsParcelWeightLimitKg(): float
    {
        return (float) $this->limits('tuffnells')['max_weight_kg'];
    }

    // This is a tariff restriction. A single oversized item still needs a manual quote.
    public function requiresDpdSpecialHandling(array $parcel): bool
    {
        $dimensions = [(float) $parcel['length'], (float) $parcel['width'], (float) $parcel['height']];

        return ! empty($parcel['non_compatible'])
            || $this->lengthPlusGirth($dimensions) > self::DPD_STANDARD_MAX_LENGTH_PLUS_GIRTH_CM;
    }

    private function lengthPlusGirth(array $dimensions): float
    {
        $longest = max($dimensions);

        return round($longest + 2 * (array_sum($dimensions) - $longest), 3);
    }

    public function accepts(string $carrier, array $parcel): bool
    {
        if (! in_array($carrier, ['dpd', 'tuffnells', 'palletways'], true)) {
            return false;
        }
        $limits = $this->limits($carrier);
        $dimensions = [(float) ($parcel['length'] ?? 0), (float) ($parcel['width'] ?? 0), (float) ($parcel['height'] ?? 0)];
        $weight = (float) ($parcel['weight'] ?? 0);
        if ($weight <= 0 || ! is_finite($weight) || min($dimensions) <= 0 || count(array_filter($dimensions, 'is_finite')) !== 3) {
            return false;
        }

        if ($carrier === 'tuffnells') {
            // Use the same precision as the quote and consignment requests.
            $dimensions = array_map('ceil', $dimensions);
            $weight = ceil($weight * 1000) / 1000;
        }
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
            'max_length_cm' => max($dimensions),
            'max_length_plus_girth_cm' => $this->lengthPlusGirth($dimensions),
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
