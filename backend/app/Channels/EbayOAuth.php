<?php

namespace App\Channels;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class EbayOAuth
{
    // eBay uses the same scope identifiers in both environments.
    public const SCOPE = 'https://api.ebay.com/oauth/api_scope';

    public const ACCOUNT_SCOPES = self::SCOPE.'/commerce.identity.readonly '.self::SCOPE.'/sell.account.readonly';

    public static function token(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] array $grant): Response
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(12)->asForm()
            ->withBasicAuth($settings['client_id'], $settings['client_secret'])
            ->post(EbayEnvironment::api().'/identity/v1/oauth2/token', $grant);
    }

    public static function consentUrl(string $state, bool $publish, bool $dispatch): string
    {
        return EbayEnvironment::consent().'?'.http_build_query([
            'client_id' => config('marketplaces.ebay-uk.client_id'),
            'redirect_uri' => config('marketplaces.ebay_runame'),
            'response_type' => 'code', 'state' => $state,
            'scope' => implode(' ', [
                self::SCOPE, self::ACCOUNT_SCOPES,
                self::SCOPE.'/sell.inventory'.($publish ? '' : '.readonly'),
                self::SCOPE.'/sell.fulfillment'.($dispatch ? '' : '.readonly'),
            ]),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** The operator pastes the full redirect into the same CLI session. Never follow the URL. */
    public static function exchange(#[\SensitiveParameter] string $redirect, string $state): string
    {
        $url = parse_url(trim($redirect));
        parse_str($url['query'] ?? '', $params);
        DispatchBlocked::unless(($url['scheme'] ?? null) === 'https' && filled($url['host'] ?? null)
            && ! isset($params['error']) && is_string($params['state'] ?? null) && hash_equals($state, $params['state'])
            && is_string($params['code'] ?? null) && filled($params['code']), 'Invalid consent response.');

        $response = self::token(config('marketplaces.ebay-uk'), [
            'grant_type' => 'authorization_code', 'code' => $params['code'],
            'redirect_uri' => config('marketplaces.ebay_runame'),
        ]);
        $refresh = $response->json('refresh_token');
        DispatchBlocked::unless($response->ok() && is_string($refresh) && preg_match('/^[!-~]+$/D', $refresh)
            && ! str_contains($refresh, "'") && ! str_contains($refresh, '\\'), 'Seller authorisation failed.');

        return $refresh;
    }
}
