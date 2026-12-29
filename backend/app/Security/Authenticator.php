<?php

namespace App\Security;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/** RFC 6238, compatible with the default profile in Google and Microsoft Authenticator. */
final class Authenticator
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function setup(#[\SensitiveParameter] string $secret, string $email): array
    {
        // A 160-bit key has exactly 32 Base32 characters, without padding.
        $bits = '';
        foreach (str_split(hex2bin($secret)) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }
        $key = '';
        foreach (str_split($bits, 5) as $group) {
            $key .= self::ALPHABET[bindec($group)];
        }
        $issuer = rawurlencode('Midia Admin');
        $uri = 'otpauth://totp/'.$issuer.':'.rawurlencode($email).'?secret='.$key.'&issuer='.$issuer;
        $image = (new PngWriter)->write(new QrCode(data: $uri, size: 320, margin: 20));

        return ['setup_key' => $key, 'qr_code' => $image->getDataUri()];
    }

    /** Return the matched time step. Persist it while holding the admin row lock to prevent replay. */
    public static function match(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, ?int $last): ?int
    {
        if (! preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }
        $current = intdiv(now()->getTimestamp(), 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            if ($last !== null && $step <= $last) {
                continue;
            }
            $mac = hash_hmac('sha1', pack('J', $step), hex2bin($secret), true);
            $offset = ord($mac[19]) & 15;
            $value = unpack('N', $mac, $offset)[1] & 0x7FFFFFFF;
            if (hash_equals(sprintf('%06d', $value % 1000000), $code)) {
                return $step;
            }
        }

        return null;
    }
}
