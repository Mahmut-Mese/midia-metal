<?php

namespace App\Shipping;

final class PalletwaysDeliveryDetails
{
    public static function checkoutRules(): array
    {
        return [
            'shipping_address_line1' => 'required|string|max:255',
            'shipping_city' => 'required|string|max:255',
            'shipping_county' => 'required|string|max:255',
            'customer_phone' => ['bail', 'required', 'string', 'max:255', static function ($attribute, $value, $fail) {
                if (self::phoneDigits($value) === '') {
                    $fail('Enter a valid delivery phone number with 7 to 15 digits.');
                }
            }],
        ];
    }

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
