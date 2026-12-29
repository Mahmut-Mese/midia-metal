<?php

namespace App\Channels;

use App\Models\Product;
use App\Support\CheckoutCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use XMLWriter;

final class GoogleMerchant
{
    private const FREE = 'google-shopping';

    private const ADS = 'google-ads';

    private const DESTINATIONS = [self::FREE => 'FREE_LISTINGS', self::ADS => 'SHOPPING_ADS'];

    public function __construct(private ChannelConnections $connections, private GoogleAccountProbe $probe) {}

    /** A full replacement feed. Only deliberately approved products may be exported. */
    public function feed(Request $request, ChannelDrafts $drafts, CheckoutCalculator $calculator, ChannelPreparation $preparation): Response
    {
        $secret = (string) config('google_channels.feed_password');
        abort_unless(app()->environment('production') && config('google_channels.merchant_enabled') === true
            && strlen($secret) >= 32 && $request->isSecure(), 404);
        if ($request->getUser() !== 'merchant' || ! hash_equals($secret, (string) $request->getPassword())) {
            return response('', 401, ['WWW-Authenticate' => 'Basic realm="Merchant feed"', 'Cache-Control' => 'private, no-store']);
        }
        $site = rtrim(config('app.frontend_url'), '/');
        abort_unless($this->https($site) && $this->connections->status(self::FREE)['status'] === 'verified', 503);
        $paid = $this->connections->status(self::ADS)['status'] === 'verified';
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', 'http://base.google.com/ns/1.0');
        $xml->startElement('channel');
        $xml->writeElement('title', 'Midia Metal UK');
        $xml->writeElement('link', $site);
        $xml->writeElement('description', 'UK product catalogue');

        $approved = fn ($query) => $query->whereNotNull('approved_at')->whereIn('channel', array_keys(self::DESTINATIONS));
        $products = Product::where('active', true)->whereHas('catalogItems.channelDrafts', $approved)
            ->with(['catalogItems.channelDrafts' => $approved])->lazyById(50);
        foreach ($products as $product) {
            $contexts = $preparation->forItems($product->catalogItems);
            foreach ($product->catalogItems as $item) {
                $channels = $item->channelDrafts->filter(fn ($draft) => $draft->approved_account === ChannelApproval::account($draft->channel))
                    ->pluck('channel');
                $free = $channels->contains(self::FREE);
                $ads = $paid && $channels->contains(self::ADS);
                if (! $free && ! $ads) {
                    continue;
                }
                $price = $calculator->itemPricePence($product, $item->selection);
                $context = $contexts[$item->id];
                $issues = $drafts->issues($product, $item, $price, self::FREE, $context);
                if (array_diff($issues, ['No available stock.'])) {
                    continue;
                }
                $profile = $context['preparation'];
                $image = $product->image;
                if (str_starts_with($image, '/uploads/')) {
                    $image = '/storage'.$image;
                }
                if (str_starts_with($image, '/')) {
                    $image = $site.$image;
                }
                if (! $this->https($image)) {
                    continue;
                }
                $options = [];
                foreach ($item->selection as $key => $value) {
                    $options['option.'.$key] = $value;
                }
                $base = $site.'/shop/'.rawurlencode($product->slug ?: $product->id).'?';
                $link = fn ($medium, $campaign) => $base.http_build_query($options + [
                    'utm_source' => 'google', 'utm_medium' => $medium, 'utm_campaign' => $campaign,
                ], '', '&', PHP_QUERY_RFC3986);
                $size = implode(' / ', $item->selection);
                $description = html_entity_decode(strip_tags($product->description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $fields = [
                    'id' => self::offerId($item->id),
                    'title' => mb_substr(trim($product->name.' '.$size), 0, 150),
                    'description' => mb_substr(trim($description), 0, 5000),
                    'link' => $link('organic', 'free_listings'),
                    'ads_redirect' => $ads ? $link('cpc', 'shopping') : null,
                    'image_link' => $image,
                    'price' => number_format($price / 100, 2, '.', '').' GBP',
                    'condition' => 'new',
                    'availability' => $item->available() > 0 ? 'in_stock' : 'out_of_stock',
                    'brand' => $profile['brand'], 'gtin' => $profile['gtin'], 'mpn' => $profile['mpn'],
                    'identifier_exists' => ! $profile['gtin'] && ! $profile['mpn'] ? 'no' : null,
                    'item_group_id' => $size ? 'midia-'.$product->id : null,
                    'size' => $size ? mb_substr($size, 0, 100) : null,
                ];
                $xml->startElement('item');
                foreach ($fields as $field => $value) {
                    if (filled($value)) {
                        $xml->writeElement('g:'.$field, preg_replace('/[^\x{9}\x{a}\x{d}\x{20}-\x{d7ff}\x{e000}-\x{fffd}\x{10000}-\x{10ffff}]/u', '', $value));
                    }
                }
                foreach (['Free_listings' => $free, 'Shopping_ads' => $ads] as $name => $allowed) {
                    $xml->writeElement($allowed ? 'g:included_destination' : 'g:excluded_destination', $name);
                }
                $xml->endElement();
            }
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function https(string $url): bool
    {
        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)
            && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_PASS);
    }

    private static function offerId(string $item): string
    {
        return 'midia-'.str_replace('-', '', $item);
    }

    private function listings()
    {
        return DB::table('channel_listings as d')
            ->leftJoin('google_product_checks as c', 'c.listing_id', '=', 'd.id')
            ->join('catalog_items as i', 'i.id', '=', 'd.item_id')
            ->whereNull('i.retired_at')->whereNotNull('d.approved_at')
            ->whereIn('d.channel', array_keys(self::DESTINATIONS))
            ->select(['d.id', 'd.channel', 'd.item_id', 'd.approved_at', 'd.approved_account', 'c.*']);
    }

    public function statuses(string $view, array $itemIds): array
    {
        $result = [];
        foreach ($this->listings()->where('d.channel', $view)->whereIn('d.item_id', $itemIds)->get() as $row) {
            $matched = $row->approved_account === ChannelApproval::account($view);
            $recent = $matched && $row->account === $row->approved_account && $row->checked_at >= $row->approved_at
                && $row->checked_at > now()->subDay()->toDateTimeString();
            $result[$row->item_id] = [
                'status' => $recent ? $row->status : ($matched ? 'Approved' : 'Account changed'),
                'issues' => $recent ? json_decode($row->issues, true) : [],
                'live' => $recent && $row->status === 'Live',
            ];
        }

        return $result;
    }

    public function liveCount(string $view): int
    {
        return $this->listings()->where('d.channel', $view)
            ->where('d.approved_account', ChannelApproval::account($view))->whereColumn('c.account', 'd.approved_account')
            ->whereColumn('c.checked_at', '>=', 'd.approved_at')->where('c.checked_at', '>', now()->subDay())
            ->where('c.status', 'Live')->count();
    }

    /** Poll processed products by their exact UK offer identity, never assume feed delivery means approval. */
    public function diagnostics(): void
    {
        if (config('google_channels.merchant_enabled') !== true || ! app()->environment('production')) {
            return;
        }
        $rows = $this->listings()->whereIn('d.approved_account', array_map(ChannelApproval::account(...), array_keys(self::DESTINATIONS)))
            ->where(fn ($query) => $query->whereNull('c.checked_at')->orWhere('c.checked_at', '<=', now()->subHours(6))
                ->orWhereColumn('c.checked_at', '<', 'd.approved_at')->orWhereColumn('c.account', '<>', 'd.approved_account'))
            ->orderBy('c.checked_at')->orderBy('d.id')->limit(20)->get();
        if ($rows->isEmpty() || ! ($http = $this->probe->verifiedClient(self::FREE))) {
            return;
        }
        $merchant = config('marketplaces.google-shopping.account_id');
        foreach ($rows->groupBy('item_id') as $item => $listings) {
            $offer = self::offerId($item);
            $response = $http->get("https://merchantapi.googleapis.com/products/v1/accounts/$merchant/products/en~GB~$offer");
            $found = $response->ok() && $response->json('offerId') === $offer;
            if (! $found && ! $response->notFound()) {
                throw new RuntimeException('Merchant diagnostics unavailable.');
            }
            foreach ($listings as $row) {
                $destination = self::DESTINATIONS[$row->channel];
                $countries = collect($response->json('productStatus.destinationStatuses', []))
                    ->firstWhere('reportingContext', $destination);
                $status = match (true) {
                    ! $found => 'Awaiting feed',
                    in_array('GB', $countries['disapprovedCountries'] ?? [], true) => 'Disapproved',
                    in_array('GB', $countries['approvedCountries'] ?? [], true) => 'Live',
                    default => 'Pending',
                };
                $issues = collect($response->json('productStatus.itemLevelIssues', []))
                    ->filter(fn ($issue) => ($issue['reportingContext'] ?? $destination) === $destination
                        && (empty($issue['applicableCountries']) || in_array('GB', $issue['applicableCountries'], true)))
                    ->pluck('code')->filter(fn ($code) => is_string($code) && preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $code))
                    ->unique()->take(10)->map(fn ($code) => 'Merchant Center: '.$code)->values()->all();
                DB::table('google_product_checks')->updateOrInsert(['listing_id' => $row->id], [
                    'account' => $row->approved_account, 'status' => $status,
                    'issues' => json_encode($issues, JSON_THROW_ON_ERROR), 'checked_at' => now(),
                ]);
            }
        }
    }
}
