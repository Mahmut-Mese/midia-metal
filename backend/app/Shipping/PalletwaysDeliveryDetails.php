<?php

namespace App\Shipping;

final class PalletwaysDeliveryDetails
{
    /** Accept common phone formatting, then send Palletways digits only. */
    public static function phoneDigits(?string $phone): string
    {
        $phone = trim((string) $phone);
        if (! preg_match('/^\+?[0-9 ().-]+$/D', $phone)) {
            return '';
        }
        $digits = preg_replace('/[^0-9]/', '', $phone);

        return preg_match('/^(?=.*[1-9])[0-9]{7,15}$/D', $digits) ? $digits : '';
    }
}
