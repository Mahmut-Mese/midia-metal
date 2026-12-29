<?php

namespace App\Channels;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class GoogleAds
{
    private const ZONE = 'Europe/London';

    private const CHANNEL = 'google-ads';

    public function __construct(private GoogleAccountProbe $probe) {}

    private function customer(): string
    {
        return (string) config('marketplaces.google-ads.customer_id');
    }

    private function url(): string
    {
        return GoogleAccountProbe::ADS.'/'.$this->customer();
    }

    private function account(): string
    {
        return hash('sha256', $this->customer());
    }

    public function summary(array $filters, int $salesPence): array
    {
        $unknown = ['spend_pence' => null, 'roas' => null];
        if (! config('google_channels.reports_enabled') || ! $this->customer()) {
            return $unknown;
        }
        $days = CarbonImmutable::parse($filters['from'])->diffInDays(CarbonImmutable::parse($filters['through'])) + 1;
        $result = DB::table('google_daily_costs')->where('account', $this->account())
            ->whereBetween('day', [$filters['from'], $filters['through']])
            ->where('checked_at', '>=', now()->subDay())
            ->selectRaw('count(*) as days, sum(micros) as cost')->first();
        if ((int) $result->days !== (int) $days) {
            return $unknown;
        }
        $cost = (int) $result->cost;

        return ['spend_pence' => (int) round($cost / 10000),
            'roas' => $cost > 0 ? round($salesPence * 10000 / $cost, 2) : null];
    }

    /** Never persist an incomplete page or count currencies other than GBP as sterling. */
    public function reports(): void
    {
        if (config('google_channels.reports_enabled') !== true || ! app()->environment('production')) {
            return;
        }
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();
        if (DB::table('google_daily_costs')->where('account', $this->account())
            ->where('day', $today->toDateString())->where('checked_at', '>', now()->subHour())->exists()) {
            return;
        }
        $http = $this->probe->verifiedClient(self::CHANNEL);
        if (! $http) {
            return;
        }
        $customer = $this->search($http, 'SELECT customer.id, customer.currency_code, customer.time_zone FROM customer LIMIT 1')[0]['customer'] ?? [];
        if (($customer['id'] ?? null) !== $this->customer() || ($customer['currencyCode'] ?? null) !== 'GBP'
            || ($customer['timeZone'] ?? null) !== self::ZONE) {
            throw new RuntimeException('Check Google Ads currency, time zone and account.');
        }
        $costs = [];
        for ($day = $today->subDays(89); $day <= $today; $day = $day->addDay()) {
            $costs[$day->toDateString()] = 0;
        }
        $query = "SELECT segments.date, metrics.cost_micros FROM campaign WHERE campaign.advertising_channel_type = 'SHOPPING' "
            ."AND segments.date BETWEEN '".array_key_first($costs)."' AND '".array_key_last($costs)."'";
        foreach ($this->search($http, $query) as $row) {
            $day = $row['segments']['date'] ?? '';
            $cost = (string) ($row['metrics']['costMicros'] ?? '');
            if (! isset($costs[$day]) || ! preg_match('/^[0-9]{1,17}$/D', $cost)) {
                throw new RuntimeException('Invalid Google Shopping spend response.');
            }
            $costs[$day] += (int) $cost;
        }
        $rows = [];
        foreach ($costs as $day => $micros) {
            $rows[] = ['account' => $this->account(), 'day' => $day, 'micros' => $micros, 'checked_at' => now()];
        }
        DB::table('google_daily_costs')->upsert($rows, ['account', 'day'], ['micros', 'checked_at']);
    }

    private function search(PendingRequest $http, string $query): array
    {
        $body = ['query' => $query];
        $rows = [];
        for ($page = 0; $page < 10; $page++) {
            $response = $http->post($this->url().'/googleAds:search', $body);
            if (! $response->ok() || ! is_array($response->json()) || $response->json('error')
                || ! is_array($response->json('results', []))
                || (! $response->json('fieldMask') && ! $response->json('results'))) {
                throw new RuntimeException('Google Ads search failed.');
            }
            array_push($rows, ...$response->json('results', []));
            if (! $token = $response->json('nextPageToken')) {
                return $rows;
            }
            $body['pageToken'] = $token;
        }
        throw new RuntimeException('Google Ads search incomplete.');
    }

    /** Only orders with a consent record are eligible. The same order ID is used for every retry. */
    public function conversions(): void
    {
        if (! app()->environment('production')) {
            return;
        }
        DB::table('google_clicks')->where('created_at', '<=', now()->subDays(89))->delete();
        $actionId = (string) config('google_channels.conversion_action_id');
        if (config('google_channels.conversions_enabled') !== true || ! preg_match('/^[1-9][0-9]{0,18}$/D', $actionId)) {
            return;
        }
        $action = 'customers/'.$this->customer().'/conversionActions/'.$actionId;
        $account = hash('sha256', $action);
        $pending = DB::table('google_clicks as c')->join('orders as o', 'o.id', '=', 'c.order_id')
            ->leftJoin('google_conversion_uploads as u', 'c.order_id', '=', 'u.order_id')
            ->where('o.order_channel', 'website')->where('o.order_attribution', 'google_ads_shopping')
            ->where('o.payment_status', 'paid')->where('o.status', '<>', 'cancelled')->where('o.total', '>', 0)
            ->whereNull('u.accepted_at')
            ->where(fn ($q) => $q->whereNull('u.order_id')->orWhere(fn ($q) => $q->where('u.account', $account)
                ->where('u.attempted_at', '<=', now()->subHours(6))))
            ->orderBy('c.created_at')->limit(10)->get(['c.*', 'o.order_number', 'o.total']);
        if ($pending->isEmpty() || ! ($http = $this->probe->verifiedClient(self::CHANNEL))) {
            return;
        }
        $failed = false;
        foreach ($pending as $order) {
            $key = ['order_id' => $order->order_id];
            DB::table('google_conversion_uploads')->updateOrInsert($key, ['account' => $account, 'attempted_at' => now()]);
            try {
                $click = Crypt::decryptString($order->gclid);
                $response = $http->post($this->url().':uploadClickConversions', [
                    'partialFailure' => true,
                    'conversions' => [[
                        'gclid' => $click, 'conversionAction' => $action,
                        'conversionDateTime' => CarbonImmutable::parse($order->created_at, 'UTC')->format('Y-m-d H:i:sP'),
                        'conversionValue' => (float) $order->total, 'currencyCode' => 'GBP', 'orderId' => $order->order_number,
                        'consent' => ['adUserData' => 'GRANTED'],
                    ]],
                ]);
                if ($response->ok() && ! $response->json('partialFailureError')
                    && $response->json('results.0.conversionAction') === $action && $response->json('results.0.gclid') === $click) {
                    DB::transaction(function () use ($key) {
                        DB::table('google_conversion_uploads')->where($key)->update(['accepted_at' => now()]);
                        DB::table('google_clicks')->where($key)->delete();
                    });

                    continue;
                }
            } catch (Throwable) {
                // Do not log click IDs, provider responses or exception messages.
            }
            $failed = true;
        }
        if ($failed) {
            throw new RuntimeException('Review pending click conversion uploads.');
        }
    }

    /** Manual CLI only. Restrict mutations to one existing Standard Shopping campaign. */
    public function setCampaign(string $id, string $status): bool
    {
        if (config('google_channels.campaigns_enabled') !== true || ! app()->runningInConsole()
            || ! preg_match('/^[1-9][0-9]{0,18}$/D', $id) || ! in_array($status, ['PAUSED', 'ENABLED'], true)
            || ! ($http = $this->probe->verifiedClient(self::CHANNEL))) {
            return false;
        }
        $name = 'customers/'.$this->customer().'/campaigns/'.$id;
        $query = "SELECT campaign.resource_name, campaign.advertising_channel_type, campaign.status FROM campaign WHERE campaign.id = $id";
        $campaign = $this->search($http, $query)[0]['campaign'] ?? [];
        if (($campaign['resourceName'] ?? null) !== $name || ($campaign['advertisingChannelType'] ?? null) !== 'SHOPPING'
            || ! in_array($campaign['status'] ?? null, ['PAUSED', 'ENABLED'], true)) {
            return false;
        }
        if ($status === $campaign['status']) {
            return true;
        }
        $result = $http->post($this->url().'/campaigns:mutate', [
            'operations' => [['update' => ['resourceName' => $name, 'status' => $status], 'updateMask' => 'status']],
        ]);

        return $result->ok() && ! $result->json('partialFailureError') && $result->json('results.0.resourceName') === $name;
    }
}
