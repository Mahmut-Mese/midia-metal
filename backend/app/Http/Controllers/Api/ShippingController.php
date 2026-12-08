<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Shipping\ShippingManager;
use App\Shipping\ShippingQuoteException;
use App\Shipping\ShippingQuoteStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShippingController extends Controller
{
    public function __construct(
        private ShippingManager $shippingManager,
        private ShippingQuoteStore $shippingQuoteStore,
    ) {}

    public function options(Request $request)
    {
        $validated = $request->validate([
            'fulfilment_method' => 'nullable|in:delivery,click_collect',
            'shipping_address_line1' => 'nullable|string|max:255',
            'shipping_address_line2' => 'nullable|string|max:255',
            'shipping_city' => 'nullable|string|max:255',
            'shipping_postcode' => 'nullable|string|max:255',
            'shipping_county' => 'nullable|string|max:255',
            'shipping_country' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.selected_variants' => 'nullable|array',
        ]);

        $fulfilment = $validated['fulfilment_method'] ?? 'delivery';
        if ($fulfilment === 'click_collect') {
            return response()->json([
                'fulfilment_method' => 'click_collect',
                'options' => [],
            ]);
        }

        if (! in_array(strtolower(trim($validated['shipping_country'] ?? 'GB')), ['gb', 'uk', 'united kingdom'], true)) {
            return response()->json([
                'message' => 'Online delivery quotes are currently available for UK addresses only.',
                'code' => 'shipping_country_unsupported',
                'carrier' => null,
            ], 422);
        }

        try {
            $options = $this->shippingManager->quoteOptions([
                'street1' => $validated['shipping_address_line1'] ?? '',
                'street2' => $validated['shipping_address_line2'] ?? '',
                'city' => $validated['shipping_city'] ?? '',
                'postcode' => $validated['shipping_postcode'] ?? '',
                'county' => $validated['shipping_county'] ?? '',
                'country' => 'GB',
            ], $validated['items']);

            $issued = collect($options)
                ->map(fn (array $option) => $this->shippingQuoteStore->issue($option))
                ->values()
                ->all();
        } catch (ShippingQuoteException $e) {
            Log::warning('Delivery quote unavailable.', [
                'reason' => $e->reason,
                'carrier' => $e->carrier,
                'product_ids' => array_column($validated['items'], 'product_id'),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
                'carrier' => $e->carrier,
            ], 422);
        } catch (Throwable $e) {
            // Provider exceptions can contain credentials, URLs or addresses.
            // Keep those out of both the public response and diagnostic log.
            Log::error('Unexpected delivery quote failure.', [
                'reason' => 'shipping_quote_failed',
                'exception_class' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'product_ids' => array_column($validated['items'], 'product_id'),
            ]);

            return response()->json([
                'message' => 'An unexpected error prevented us from calculating delivery. Please try again or contact us for a delivery quote.',
                'code' => 'shipping_quote_failed',
                'carrier' => null,
            ], 422);
        }

        return response()->json([
            'fulfilment_method' => 'delivery',
            'options' => $issued,
        ]);
    }
}
