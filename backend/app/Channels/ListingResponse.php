<?php

namespace App\Channels;

use Illuminate\Http\Client\Response;
use UnexpectedValueException;

final class ListingResponse
{
    public static function check(bool $ok): void
    {
        if (! $ok) {
            throw new UnexpectedValueException;
        }
    }

    public static function json(Response $response, int $status = 200): array
    {
        $data = $response->json();
        self::check($response->status() === $status && is_array($data) && empty($data['errors']));

        return $data;
    }

    public static function id(mixed $value): string
    {
        self::check(is_string($value) && trim($value) !== '' && mb_strlen($value) <= 128);

        return $value;
    }

    public static function quantity(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= 2147483647 ? $value : null;
    }

    public static function price(mixed $currency, mixed $amount): ?int
    {
        if ($currency !== 'GBP' || ! is_numeric($amount) || ! preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string) $amount)) {
            return null;
        }
        $pence = (int) round((float) $amount * 100);

        return $pence > 0 && $pence <= 2147483647 ? $pence : null;
    }

    public static function gtin(mixed $value): ?string
    {
        return is_string($value) && ChannelPreparation::validGtin($value) ? $value : null;
    }
}
