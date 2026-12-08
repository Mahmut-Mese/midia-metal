<?php

namespace App\Shipping;

/** Fuel pricing selected for customer checkout. */
class PalletwaysFuelPolicy
{
    public function current(): array
    {
        $prefix = 'services.shipping.carriers.palletways.';
        $mode = config($prefix.'fuel_mode');
        $value = config($prefix.'fuel_percent');
        if ($mode === 'merchant_estimate') {
            return ['mode' => $mode, 'percent' => $this->percentage($value), 'basis' => 'base_carriage'];
        }

        $basis = config($prefix.'fuel_basis');
        $from = config($prefix.'fuel_valid_from');
        $until = config($prefix.'fuel_valid_until');
        $source = config($prefix.'fuel_source');
        $today = now('Europe/London')->toDateString();

        $required = [$mode, $value, $from, $until, $source];
        if ($mode === 'percentage') {
            $required[] = $basis;
        }
        foreach ($required as $term) {
            if ($term === null || (is_string($term) && trim($term) === '')) {
                throw new ShippingQuoteException('palletways_fuel_unconfirmed', 'Palletways fuel-surcharge terms have not been confirmed. Please contact us for a delivery quote.', 'palletways');
            }
        }

        $percent = $this->percentage($value);
        if (! in_array($mode, ['percentage', 'included'], true)
            || ! $this->validDate($from) || ! $this->validDate($until) || $until < $from
            || ! is_string($source) || trim($source) === '') {
            throw $this->invalid();
        }
        if ($mode === 'included') {
            if ($percent !== 0.0) {
                throw $this->invalid();
            }
            $basis = 'included';
        } elseif (! in_array($basis, ['base_carriage', 'carriage_and_tail_lift'], true)) {
            throw $this->invalid();
        }
        if ($from > $today) {
            throw new ShippingQuoteException('palletways_fuel_not_yet_valid', 'Palletways fuel-surcharge terms are not yet valid. Please contact us for a delivery quote.', 'palletways');
        }
        if ($until < $today) {
            throw new ShippingQuoteException('palletways_fuel_expired', 'Palletways fuel-surcharge terms have expired. Please contact us for a delivery quote.', 'palletways');
        }

        return [
            'mode' => $mode, 'percent' => $percent, 'basis' => $basis,
            'valid_from' => $from, 'valid_until' => $until,
            // Keep account correspondence/references out of the public API.
            'evidence_fingerprint' => hash('sha256', trim($source)),
        ];
    }

    private function percentage(mixed $value): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > 100) {
            throw $this->invalid();
        }

        return (float) $value;
    }

    private function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    private function invalid(): ShippingQuoteException
    {
        return new ShippingQuoteException('palletways_fuel_invalid', 'Palletways fuel-surcharge settings need correcting before delivery can be priced. Please contact us for a delivery quote.', 'palletways');
    }
}
