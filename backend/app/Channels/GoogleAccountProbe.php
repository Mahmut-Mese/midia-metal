<?php

namespace App\Channels;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Check access to the configured account without reading products, campaigns or spend. */
final class GoogleAccountProbe
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function check(string $channel, #[\SensitiveParameter] array $settings): bool
    {
        try {
            $merchant = $channel === 'google-shopping';
            $id = (string) ($settings[$merchant ? 'account_id' : 'customer_id'] ?? '');
            $headers = [];
            if ($merchant) {
                if (! preg_match('/^[1-9][0-9]{0,18}$/D', $id)) {
                    return false;
                }
            } elseif ($channel === 'google-ads') {
                $manager = (string) ($settings['login_customer_id'] ?? '');
                $developer = $settings['developer_token'] ?? '';
                if (! preg_match('/^[0-9]{10}$/D', $id) || ! preg_match('/^\S+$/D', $developer)
                    || ($manager !== '' && ! preg_match('/^[0-9]{10}$/D', $manager))) {
                    return false;
                }
                $headers['developer-token'] = $developer;
                if ($manager !== '') {
                    $headers['login-customer-id'] = $manager;
                }
            } else {
                return false;
            }

            $grant = $merchant && filled($settings['credentials_file'] ?? null)
                ? $this->serviceGrant($settings['credentials_file'])
                : $this->refreshGrant($settings);
            if (! $grant) {
                return false;
            }
            $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10);
            $exchange = (clone $http)->asForm()->post(self::TOKEN_URL, $grant);
            $token = $exchange->json('access_token');
            if (! $exchange->ok() || ! is_string($token) || ! preg_match('/^\S+$/D', $token)) {
                return false;
            }
            $http->withToken($token);
            if ($merchant) {
                $response = $http->get("https://merchantapi.googleapis.com/accounts/v1/accounts/$id", [
                    'fields' => 'name,accountId',
                ]);

                return $response->ok() && $response->json('name') === "accounts/$id"
                    && $response->json('accountId') === $id;
            }

            // Google Ads uses POST for read-only GAQL searches, including manager-account access.
            $response = $http->withHeaders($headers)->post("https://googleads.googleapis.com/v26/customers/$id/googleAds:search", [
                'query' => 'SELECT customer.id FROM customer LIMIT 1',
            ]);

            return $response->ok() && $response->json('results.0.customer.id') === $id;
        } catch (Throwable) {
            // Provider responses and signing errors can carry sensitive data.
            return false;
        }
    }

    private function refreshGrant(#[\SensitiveParameter] array $settings): ?array
    {
        $grant = ['grant_type' => 'refresh_token'];
        foreach (['client_id', 'client_secret', 'refresh_token'] as $key) {
            if (! is_string($settings[$key] ?? null) || blank($settings[$key])) {
                return null;
            }
            $grant[$key] = $settings[$key];
        }

        return $grant;
    }

    private function serviceGrant(string $file): ?array
    {
        $path = str_starts_with($file, '/') ? realpath($file) : false;
        if (! $path || ! is_file($path) || ! is_readable($path) || filesize($path) > 65536
            || str_starts_with($path, public_path().'/') || preg_match('~/(?:public|public_html)/~i', $path)) {
            return null;
        }
        $key = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (($key['type'] ?? null) !== 'service_account' || ($key['token_uri'] ?? self::TOKEN_URL) !== self::TOKEN_URL
            || ! filter_var($key['client_email'] ?? '', FILTER_VALIDATE_EMAIL)
            || ! str_starts_with($key['private_key'] ?? '', '-----BEGIN PRIVATE KEY-----')) {
            return null;
        }

        // Short-lived OAuth JWT assertion. Never follow a token endpoint from the JSON file.
        $issued = now()->timestamp;
        $header = $this->encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->encode(json_encode([
            'iss' => $key['client_email'], 'scope' => 'https://www.googleapis.com/auth/content',
            'aud' => self::TOKEN_URL, 'iat' => $issued, 'exp' => $issued + 300,
        ], JSON_THROW_ON_ERROR));
        if (! openssl_sign("$header.$claims", $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            return null;
        }

        return [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => "$header.$claims.".$this->encode($signature),
        ];
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
