<?php

namespace App\Channels;

use App\Models\Order;
use App\Services\OrderRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ChannelOrders
{
    private const TIMEZONE = 'Europe/London';

    public function __construct(private OrderRevenue $revenue) {}

    public function filters(Request $request, ?string $view = null): array
    {
        $filters = $request->validate([
            'from' => 'required_with:through|date_format:Y-m-d',
            'through' => 'required_with:from|date_format:Y-m-d|after_or_equal:from',
            'channel' => 'sometimes|in:website,amazon-uk,ebay-uk',
            'attribution' => 'sometimes|in:google_shopping',
        ]);
        if ($view !== null) {
            $today = CarbonImmutable::now(self::TIMEZONE);
            $filters = [
                'channel' => $view === 'google-shopping' ? 'website' : $view,
                'from' => $filters['from'] ?? $today->subDays(6)->toDateString(),
                'through' => $filters['through'] ?? $today->toDateString(),
            ];
            if ($view === 'google-shopping') {
                $filters['attribution'] = 'google_shopping';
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
            $query->whereIn('order_attribution', ['google_free', 'google_ads_shopping']);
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
