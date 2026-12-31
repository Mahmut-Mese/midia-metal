<?php

namespace App\Channels;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

final class EbayOrderSignature
{
    public function valid(string $body, string $header): bool
    {
        if ($header === '' || strlen($header) > 2048) {
            return false;
        }
        $fields = json_decode(base64_decode($header, true) ?: '', true, 4);
        $kid = $fields['kid'] ?? null;
        $sig = $fields['signature'] ?? null;
        if (! is_string($kid) || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $kid)
            || ! is_string($sig) || ! ($signature = base64_decode($sig, true))
            || ! is_string($fields['alg'] ?? null) || ! in_array(strtoupper($fields['alg']), ['ECDSA', 'ECC'], true)
            || ! is_string($fields['digest'] ?? null)) {
            return false;
        }
        $digest = strtoupper(str_replace('-', '', $fields['digest']));
        if (! in_array($digest, ['SHA256', 'SHA1'], true)) {
            return false;
        }
        $cache = 'ebay-order-key:'.hash('sha256', EbayEnvironment::api().'|'.$kid);
        $key = Cache::remember($cache, 3600, fn () => $this->fetch($kid));
        if ($key['digest'] !== $digest) {
            return false;
        }

        return openssl_verify($body, $signature, $key['pem'], $digest === 'SHA256' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1) === 1;
    }

    private function fetch(string $kid): array
    {
        if (! RateLimiter::attempt('ebay-order-key-fetch', 12, fn () => true)) {
            throw new RuntimeException;
        }
        $token = EbayOAuth::token(config('marketplaces.ebay-uk'), ['grant_type' => 'client_credentials', 'scope' => EbayOAuth::SCOPE]);
        if (! $token->ok() || blank($token->json('access_token'))) {
            throw new RuntimeException;
        }
        $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
            ->withToken($token->json('access_token'))->get(EbayEnvironment::api().'/commerce/notification/v1/public_key/'.$kid);
        $key = $response->json('key');
        if (! $response->ok() || ! is_string($key) || ! is_string($response->json('digest'))) {
            throw new RuntimeException;
        }
        $pem = str_contains($key, '-----BEGIN PUBLIC KEY-----') ? $key
            : "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n")."-----END PUBLIC KEY-----\n";
        $public = openssl_pkey_get_public($pem);
        if (! $public || openssl_pkey_get_details($public)['type'] !== OPENSSL_KEYTYPE_EC) {
            throw new RuntimeException;
        }

        return ['pem' => $pem, 'digest' => strtoupper(str_replace('-', '', $response->json('digest')))];
    }
}
