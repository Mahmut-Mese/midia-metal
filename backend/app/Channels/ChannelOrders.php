<?php

namespace App\Channels;

use App\Models\Order;
use App\Services\OrderRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChannelOrders
{
    private const TIMEZONE = 'Europe/London';

    private const SHOPPING_SOURCES = ['google_free', 'google_ads_shopping'];

    public function __construct(private OrderRevenue $revenue) {}

    public function filters(Request $request, ?string $view = null): array
    {
        $filters = $request->validate([
            'from' => 'required_with:through|date_format:Y-m-d',
            'through' => 'required_with:from|date_format:Y-m-d|after_or_equal:from',
            'channel' => ['sometimes', 'string', Rule::in(['website', ...ChannelDrafts::MARKETPLACES])],
            'attribution' => ['sometimes', 'string', Rule::in(['google_shopping', ...self::SHOPPING_SOURCES])],
        ]);
        if ($view !== null) {
            $today = CarbonImmutable::now(self::TIMEZONE);
            $filters['from'] ??= $today->subDays(6)->toDateString();
            $filters['through'] ??= $today->toDateString();
            $channel = in_array($view, ['google-shopping', 'google-ads'], true) ? 'website' : $view;
            if (isset($filters['channel']) && $filters['channel'] !== $channel) {
                throw ValidationException::withMessages(['channel' => 'Choose the order source for this channel.']);
            }
            $filters['channel'] = $channel;
            // Legacy Shopping links show all Shopping orders. New tabs request
            // free and paid separately, both within the Website order source.
            if ($view === 'google-shopping' || $view === 'google-ads') {
                $paid = $view === 'google-ads';
                $filters['attribution'] ??= $paid ? 'google_ads_shopping' : 'google_shopping';
                if ($paid !== ($filters['attribution'] === 'google_ads_shopping')) {
                    throw ValidationException::withMessages(['attribution' => 'Choose the matching Google Shopping view.']);
                }
            }
        }
        if (isset($filters['attribution']) && ($filters['channel'] ?? null) !== 'website') {
            throw ValidationException::withMessages(['channel' => 'Shopping attribution only applies to website orders.']);
        }

        return $filters;
    }

    public function apply(Builder $query, array $filters): Builder
    {
        if (isset($filters['channel'])) {
            $query->where('order_channel', $filters['channel']);
        }
        if (isset($filters['attribution'])) {
            $query->whereIn('order_attribution', $filters['attribution'] === 'google_shopping'
                ? self::SHOPPING_SOURCES : [$filters['attribution']]);
        }
        if (isset($filters['from'])) {
            $start = CarbonImmutable::parse($filters['from'], self::TIMEZONE)->startOfDay()->utc();
            $end = CarbonImmutable::parse($filters['through'], self::TIMEZONE)->startOfDay()->addDay()->utc();
            $query->whereRaw('COALESCE(placed_at, created_at) >= ? AND COALESCE(placed_at, created_at) < ?', [$start, $end]);
        }

        return $query->orderByRaw('COALESCE(placed_at, created_at) DESC')->orderByDesc('id');
    }

    public function summary(array $filters): array
    {
        $query = $this->apply(Order::query(), $filters);
        $recent = [];
        $sales = $total = $dispatch = $unknown = 0;
        foreach ($query->select(['id', 'order_number', 'total', 'status', 'payment_status',
            'refunded_amount', 'fulfilment_owner', 'shipping_metadata', 'placed_at', 'created_at'])->cursor() as $order) {
            $total++;
            $amounts = $this->revenue->amounts($order);
            $sales += $amounts['net_collected'];
            $unknown += $amounts['unreconciled_orders'];
            if ($order->fulfilment_owner === 'seller' && ! $order->isClickAndCollect()
                && in_array($order->payment_status, ['paid', 'partially_refunded'], true)
                && ! in_array($order->status, ['cancelled', 'shipped', 'delivered', 'collected'], true)) {
                $dispatch++;
            }
            if (count($recent) < 5) {
                $recent[] = [
                    'id' => $order->id, 'number' => $order->order_number, 'status' => $order->status,
                    'date' => ($order->placed_at ?? $order->created_at)->copy()->timezone(self::TIMEZONE)->toDateString(),
                    'total_pence' => (int) round((float) $order->total * 100),
                ];
            }
        }

        return ['total' => $total, 'sales_pence' => $sales, 'awaiting_dispatch' => $dispatch,
            'unreconciled' => $unknown, 'recent' => $recent, 'filters' => $filters];
    }
}
