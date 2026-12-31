<?php

namespace App\Channels;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/** Account access is independent of publication, imports, dispatch and spending. */
final class ChannelConnections
{
    private const OAUTH = ['client_id', 'client_secret', 'refresh_token'];

    public function __construct(private SellerAccountProbe $sellers, private GoogleAccountProbe $google) {}

    public function enabled(): bool
    {
        return app()->environment('production') && config('marketplaces.checks_enabled') === true;
    }

    /** No remote reads on page load. Never put raw account identifiers or credentials in cache. */
    public function status(string $channel): array
    {
        $settings = $this->settings($channel);
        $required = match ($channel) {
            'google-shopping' => filled($settings['credentials_file'] ?? null)
                ? ['account_id', 'credentials_file'] : ['account_id', ...self::OAUTH],
            'google-ads' => ['customer_id', 'developer_token', ...self::OAUTH],
            default => ['seller', ...self::OAUTH],
        };
        foreach ($required as $field) {
            if (! is_string($settings[$field] ?? null) || blank($settings[$field])) {
                return ['status' => 'missing', 'checked_at' => null];
            }
        }
        if (! EbayEnvironment::allows($channel) || config('marketplaces.checks_enabled') !== true) {
            return ['status' => 'disabled', 'checked_at' => null];
        }

        $result = Cache::get($this->key($channel, $settings));
        if (! $result) {
            return ['status' => 'unchecked', 'checked_at' => null];
        }
        $checked = CarbonImmutable::createFromTimestampUTC($result['time']);

        return [
            'status' => ! $result['ok'] ? 'failed' : ($checked->lte(now()->subDay()) ? 'stale' : 'verified'),
            'checked_at' => $checked->toIso8601String(),
        ];
    }

    public function check(string $channel): array
    {
        $current = $this->status($channel);
        if (in_array($current['status'], ['missing', 'disabled'], true)) {
            return $current;
        }
        $settings = $this->settings($channel);
        $key = $this->key($channel, $settings);
        $lock = Cache::lock($key.':checking', 90);
        if (! $lock->get()) {
            return $current;
        }
        try {
            try {
                $client = in_array($channel, ChannelDrafts::MARKETPLACES, true) ? $this->sellers : $this->google;
                $ok = $client->check($channel, $settings);
            } catch (Throwable) {
                // Exceptions can contain provider URLs, OAuth responses or contact data.
                $ok = false;
            }
            Cache::put($key, ['ok' => $ok, 'time' => now()->timestamp], now()->addWeek());
        } finally {
            $lock->release();
        }

        return $this->status($channel);
    }

    /** One channel per scheduler run. Refresh before expiry, back off after a failed check. */
    public function checkNext(): void
    {
        if (! $this->enabled()) {
            return;
        }
        foreach (ChannelDrafts::DESTINATIONS as $channel) {
            $state = $this->status($channel);
            if ($state['status'] === 'unchecked' || ($state['checked_at'] && CarbonImmutable::parse($state['checked_at'])
                ->lte(now()->subHours($state['status'] === 'failed' ? 1 : 12)))) {
                $this->check($channel);

                return;
            }
        }
    }

    private function settings(string $channel): array
    {
        if (! in_array($channel, ChannelDrafts::DESTINATIONS, true)) {
            throw new InvalidArgumentException('Unknown sales channel.');
        }

        return config("marketplaces.$channel", []);
    }

    private function key(string $channel, array $settings): string
    {
        // Changing a credential must immediately invalidate the previous account result.
        if ($channel === 'ebay-uk') {
            $settings['environment'] = config('marketplaces.ebay_environment');
        }
        $path = $settings['credentials_file'] ?? null;
        if (is_string($path) && str_starts_with($path, '/')) {
            $settings['file_version'] = @filemtime($path);
        }

        return 'channel-access:'.$channel.':'.hash_hmac('sha256', serialize($settings), config('app.key'));
    }
}
