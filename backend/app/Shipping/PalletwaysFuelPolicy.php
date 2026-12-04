<?php

namespace App\Shipping;

use RuntimeException;

/** Account-confirmed fuel terms; an absent rate is never a zero rate. */
class PalletwaysFuelPolicy
{
    public function current(): array
    {
        $prefix = 'services.shipping.carriers.palletways.';
        $mode = config($prefix.'fuel_mode');
        $value = config($prefix.'fuel_percent');
        $basis = config($prefix.'fuel_basis');
        $from = config($prefix.'fuel_valid_from');
        $until = config($prefix.'fuel_valid_until');
        $source = config($prefix.'fuel_source');
        $today = now('Europe/London')->toDateString();

        if (! in_array($mode, ['percentage', 'included'], true)
            || ! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > 100
            || ! $this->validDate($from) || ! $this->validDate($until) || $from > $today || $until < $today || $until < $from
            || ! is_string($source) || trim($source) === '') {
            throw $this->unavailable();
        }
        if ($mode === 'included') {
            if ((float) $value !== 0.0) {
                throw $this->unavailable();
            }
            $basis = 'included';
        } elseif (! in_array($basis, ['base_carriage', 'carriage_and_tail_lift'], true)) {
            throw $this->unavailable();
        }

        return [
            'mode' => $mode, 'percent' => (float) $value, 'basis' => $basis,
            'valid_from' => $from, 'valid_until' => $until,
            // Keep account correspondence/references out of the public API.
            'evidence_fingerprint' => hash('sha256', trim($source)),
        ];
    }

    private function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    private function unavailable(): RuntimeException
    {
        return new RuntimeException('Pallet delivery needs a current confirmed fuel rate. Please contact us for a delivery quote.');
    }
}
