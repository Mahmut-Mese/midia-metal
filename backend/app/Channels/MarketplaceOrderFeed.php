<?php

namespace App\Channels;

use App\Inventory\ProductCodes;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use UnexpectedValueException;

/** Trusted origins only. Never follow an eBay next URL or retain an unfiltered order. */
final class MarketplaceOrderFeed
{
    public function page(PendingRequest $http, string $channel, string $stream, CarbonImmutable $from, CarbonImmutable $to, ?string $next): array
    {
        $refunds = $stream === 'refunds';
        if ($refunds) {
            $url = MarketplaceClient::AMAZON.'/finances/2024-06-19/transactions';
            $query = ['marketplaceId' => MarketplaceClient::UK, 'postedAfter' => $from->toIso8601ZuluString(),
                'postedBefore' => $to->toIso8601ZuluString(), 'nextToken' => $next];
        } elseif ($channel === 'amazon-uk') {
            $url = MarketplaceClient::AMAZON.'/orders/2026-01-01/orders';
            $query = ['marketplaceIds' => MarketplaceClient::UK, 'lastUpdatedAfter' => $from->toIso8601ZuluString(),
                'lastUpdatedBefore' => $to->toIso8601ZuluString(), 'includedData' => 'FULFILLMENT,CANCELLATION,PROCEEDS',
                'maxResultsPerPage' => 100, 'paginationToken' => $next];
        } else {
            $url = 'https://api.ebay.com/sell/fulfillment/v1/order';
            $query = ['filter' => 'lastmodifieddate:['.$from->format('Y-m-d\TH:i:s.v\Z').'..'.$to->format('Y-m-d\TH:i:s.v\Z').']',
                'limit' => 100, 'offset' => (int) $next];
        }
        $response = $http->get($url, array_filter($query, fn ($value) => $value !== null));
        $rows = $response->json($refunds ? 'payload.transactions' : 'orders');
        if ($channel === 'ebay-uk' && $rows === null && $response->json('total') === 0) {
            $rows = [];
        }
        if (! $response->ok() || $response->json('errors') || $response->json('warnings') || ! is_array($rows) || ! array_is_list($rows)) {
            throw new UnexpectedValueException;
        }
        if ($channel === 'ebay-uk') {
            $offset = (int) $next + count($rows);
            $total = $response->json('total');
            if (! is_int($total) || $offset > $total || ($offset < $total && ! $rows)) {
                throw new UnexpectedValueException;
            }
            $continuation = $offset < $total ? (string) $offset : null;
        } else {
            $continuation = $response->json($refunds ? 'payload.nextToken' : 'pagination.nextToken');
        }
        if ($continuation !== null && (! is_string($continuation) || blank($continuation) || $continuation === $next)) {
            throw new UnexpectedValueException;
        }

        return [$rows, $continuation];
    }

    public function order(string $channel, array $row): ?array
    {
        $amazon = $channel === 'amazon-uk';
        $id = $row['orderId'] ?? '';
        if (! preg_match($amazon ? '/^\d{3}-\d{7}-\d{7}$/D' : '/^\d{2}-\d{5}-\d{5}$/D', $id)) {
            throw new UnexpectedValueException;
        }
        $lines = $row[$amazon ? 'orderItems' : 'lineItems'] ?? [];
        $shipping = 0;
        $refund = null;
        if ($amazon) {
            $fulfilment = $row['fulfillment'] ?? [];
            if (data_get($row, 'salesChannel.marketplaceId') !== MarketplaceClient::UK) {
                throw new UnexpectedValueException;
            }
            $seller = match ($fulfilment['fulfilledBy'] ?? null) {
                'MERCHANT' => true,
                'AMAZON' => false,
                default => throw new UnexpectedValueException,
            };
            $state = match ($fulfilment['fulfillmentStatus'] ?? null) {
                'PENDING', 'PENDING_AVAILABILITY' => 'pending',
                'UNSHIPPED', 'PARTIALLY_SHIPPED', 'UNFULFILLABLE' => 'processing',
                'SHIPPED' => 'shipped',
                'CANCELLED' => 'cancelled',
                default => throw new UnexpectedValueException,
            };
            $service = $fulfilment['fulfillmentServiceLevel'] ?? null;
            $by = data_get($fulfilment, 'shipByWindow.latestDateTime');
            $money = data_get($row, 'proceeds.grandTotal');
            $paid = $state !== 'pending' && $state !== 'cancelled';
            $review = $fulfilment['fulfillmentStatus'] !== 'UNSHIPPED' || ! empty($row['programs']) || ! empty($row['associatedOrders']);
            foreach (data_get($row, 'proceeds.breakdowns', []) as $part) {
                if ($part['type'] === 'SHIPPING') {
                    $shipping += $this->pence($part['subtotal']);
                }
            }
        } else {
            if (($row['sellerId'] ?? null) !== config('marketplaces.ebay-uk.seller')) {
                throw new UnexpectedValueException;
            }
            $markets = array_unique(array_column($lines, 'purchaseMarketplaceId'));
            if (count($markets) === 1 && ! in_array('EBAY_GB', $markets, true)) {
                return null;
            }
            if (! $lines || collect($lines)->contains(fn ($line) => ($line['purchaseMarketplaceId'] ?? null) !== 'EBAY_GB')) {
                throw new UnexpectedValueException;
            }
            $step = data_get($row, 'fulfillmentStartInstructions.0', []);
            $seller = empty($step['ebaySupportedFulfillment']) && empty($row['program']['fulfillmentProgram']);
            $service = data_get($step, 'shippingStep.shippingServiceCode');
            $by = collect($lines)->pluck('lineItemFulfillmentInstructions.shipByDate')->filter()->min();
            $money = data_get($row, 'pricingSummary.total');
            $delivery = data_get($row, 'pricingSummary.deliveryCost');
            $shipping = $delivery ? $this->pence($delivery) : 0;
            $payment = $row['orderPaymentStatus'] ?? null;
            $paid = in_array($payment, ['PAID', 'PARTIALLY_REFUNDED', 'FULLY_REFUNDED'], true);
            $cancel = data_get($row, 'cancelStatus.cancelState');
            $fulfilled = $row['orderFulfillmentStatus'] ?? null;
            $state = match (true) {
                $cancel === 'CANCELED' => 'cancelled',
                $fulfilled === 'FULFILLED' => 'shipped',
                $paid => 'processing',
                default => 'pending',
            };
            $review = $cancel !== 'NONE_REQUESTED' || $fulfilled !== 'NOT_STARTED'
                || count($row['fulfillmentStartInstructions'] ?? []) !== 1 || ($step['fulfillmentInstructionsType'] ?? null) !== 'SHIP_TO'
                || ! empty($row['program']) || ! empty($row['buyerCheckoutNotes']);
            $refund = 0;
            foreach (data_get($row, 'paymentSummary.refunds', []) as $entry) {
                if (($entry['refundStatus'] ?? null) === 'REFUNDED') {
                    $refund += $this->pence($entry['amount']);
                } else {
                    $review = true;
                }
            }
            if ($payment === 'PARTIALLY_REFUNDED' && ! $refund) {
                $refund = null;
            }
        }
        $total = $money ? $this->pence($money) : null;
        if ($paid && $total === null) {
            throw new UnexpectedValueException;
        }
        if (! $amazon && $payment === 'FULLY_REFUNDED') {
            $refund = $total;
        }
        if ($refund > $total || (! $lines && $state !== 'cancelled')) {
            throw new UnexpectedValueException;
        }
        $items = [];
        foreach ($lines as $line) {
            $sku = $amazon ? data_get($line, 'product.sellerSku') : ($line['sku'] ?? null);
            $qty = $line[$amazon ? 'quantityOrdered' : 'quantity'] ?? 0;
            if (! is_int($qty) || $qty < 1 || $qty > 2147483647) {
                throw new UnexpectedValueException;
            }
            // Store only local catalogue identifiers, never vendor titles or notes.
            $sku = is_string($sku) && preg_match(ProductCodes::FORMAT, $sku) ? $sku : null;
            $price = $amazon ? data_get($line, 'product.price.unitPrice') : ($line['lineItemCost'] ?? null);
            $unit = $price ? (int) round($this->pence($price) / ($amazon ? 1 : $qty)) : null;
            $items[] = compact('sku', 'qty', 'unit');
            $review = $review || ! empty($line['cancellation']) || ! empty($line['programs']) || $qty > 100;
        }
        $created = $this->time($row[$amazon ? 'createdTime' : 'creationDate']);
        $updated = $this->time($row[$amazon ? 'lastUpdatedTime' : 'lastModifiedDate']);
        $deadline = $by ? $this->time($by) : null;
        $review = $seller && $state === 'processing' && ($review || ! $deadline || ! $service || $service !== config("marketplaces.$channel.service"));
        $service = $service === config("marketplaces.$channel.service") ? $service : null;

        return compact('channel', 'id', 'items', 'state', 'created', 'updated', 'deadline', 'service', 'seller', 'paid', 'total', 'shipping', 'refund', 'review');
    }

    /** Never substitute Amazon's net payout (which includes seller fees) for a customer refund. */
    public function refund(array $row): ?array
    {
        if (strtolower($row['transactionType'] ?? '') !== 'refund') {
            return null;
        }
        $seller = data_get($row, 'sellingPartnerMetadata.sellingPartnerId');
        $market = data_get($row, 'sellingPartnerMetadata.marketplaceId');
        $id = collect($row['relatedIdentifiers'] ?? [])->firstWhere('relatedIdentifierName', 'ORDER_ID')['relatedIdentifierValue'] ?? '';
        if (($seller && $seller !== config('marketplaces.amazon-uk.seller')) || ($market && $market !== MarketplaceClient::UK)
            || ! preg_match('/^\d{3}-\d{7}-\d{7}$/D', $id) || blank($row['transactionId'] ?? null)) {
            throw new UnexpectedValueException;
        }
        $key = hash('sha256', $row['transactionId']);
        $parts = collect($row['breakdowns'] ?? [])->filter(fn ($part) => strtolower(str_replace(' ', '', $part['breakdownType'] ?? '')) === 'refundedsales');
        $amount = null;
        if ($parts->count() === 1 && in_array($row['transactionStatus'] ?? null, ['RELEASED', 'DEFERRED_RELEASED'], true)) {
            $gross = $parts->first()['breakdownAmount'];
            if (is_numeric($gross['currencyAmount']) && $gross['currencyAmount'] < 0) {
                $amount = $this->pence(['currencyCode' => $gross['currencyCode'], 'amount' => abs($gross['currencyAmount'])]);
            }
        }

        return compact('id', 'key', 'amount');
    }

    private function time(string $value): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
            throw new UnexpectedValueException;
        }

        return CarbonImmutable::parse($value)->utc();
    }

    private function pence(array $money): int
    {
        $amount = (string) ($money['amount'] ?? $money['value'] ?? '');
        if (($money['currencyCode'] ?? $money['currency'] ?? null) !== 'GBP' || ! preg_match('/^\d{1,8}(?:\.\d\d?0*)?$/D', $amount)) {
            throw new UnexpectedValueException;
        }

        return (int) round((float) $amount * 100);
    }
}
