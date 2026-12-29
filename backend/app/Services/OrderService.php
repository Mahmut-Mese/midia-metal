<?php

namespace App\Services;

use App\Inventory\InventoryReservations;
use App\Mail\AdminNotification;
use App\Mail\CustomerOrderConfirmation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Shipping\PalletwaysDeliveryDetails;
use App\Shipping\ShippingManager;
use App\Shipping\TuffnellsGateway;
use App\Support\CheckoutCalculator;
use App\Support\ProductVariantResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orchestrates order placement: calculates totals, creates the order + items
 * in a DB transaction, decrements stock, and dispatches notification emails.
 *
 * Extracted from FormController::order() to keep the controller thin.
 */
class OrderService
{
    public function __construct(
        private CheckoutCalculator $checkoutCalculator,
        private StripePaymentVerifier $stripeVerifier,
        private StripeCheckoutContext $checkoutContext,
        private DirectBankTransfer $bankTransfer,
        private InventoryReservations $inventory,
    ) {}

    /**
     * Place a new order from validated checkout data.
     *
     * @param  array  $validated  The validated request data from FormController
     * @return Order The created order
     *
     * @throws PaymentVerificationException If Stripe verification fails
     */
    public function place(array $validated, ?Customer $authenticatedCustomer = null, mixed $shopping = null): Order
    {
        $paymentMethod = $validated['payment_method'];
        $bank = $paymentMethod === 'bank_transfer';
        $context = [];
        $attemptHash = $requestHash = null;
        if ($bank) {
            $attemptHash = hash('sha256', strtolower($validated['payment_attempt_id']));
            $requestHash = hash('sha256', json_encode([
                $authenticatedCustomer?->id, Arr::sortRecursive($validated),
            ], JSON_THROW_ON_ERROR));
            $lookup = ['bank_transfer_attempt_hash' => $attemptHash];
        } else {
            $context = $this->checkoutContext->validatedContext($validated, $authenticatedCustomer);
            if (isset($context['delivery_phone'])) {
                $validated['customer_phone'] = $context['delivery_phone'];
            }
            $lookup = ['stripe_payment_intent_id' => $validated['stripe_payment_intent_id']];
        }
        if ($existing = $this->previousOrder($lookup, $requestHash)) {
            return $existing;
        }

        // Calculate totals via CheckoutCalculator
        $totals = $this->checkoutCalculator->calculate(
            $validated['items'],
            $validated['coupon_code'] ?? null,
            $validated['fulfilment_method'] ?? 'delivery',
            $validated['shipping_option_token'] ?? null,
            ShippingManager::checkoutAddress($validated),
            $context['shipping_option'] ?? null,
            $bank ? [] : $this->inventory->credits(intent: $validated['stripe_payment_intent_id']),
        );

        $subtotal = $totals['subtotal'];
        $shipping = $totals['shipping'];
        $discountAmount = $totals['discount_amount'];
        $taxAmount = $totals['tax_amount'];
        $total = $totals['total'];
        $orderNumber = $this->generateOrderNumber();

        if ($bank) {
            $pence = (int) round($total * 100);
            if ($pence <= 0 || $pence !== (int) round($validated['expected_total'] * 100)) {
                throw ValidationException::withMessages([
                    'expected_total' => 'The order total has changed. Review your basket and delivery option before placing the order.',
                ]);
            }
            if (isset($totals['shipping_option']['carrier_options']['palletways'])) {
                validator($validated, PalletwaysDeliveryDetails::checkoutRules())->validate();
            } elseif (isset($totals['shipping_option']['carrier_options']['tuffnells'])) {
                validator($validated, TuffnellsGateway::checkoutRules())->validate();
            }
            $paymentStatus = 'pending';
            $receiptUrl = null;
            $bankTransferDetails = $this->bankTransfer->instructions($orderNumber, $pence);
        } else {
            $result = $this->stripeVerifier->verify($validated['stripe_payment_intent_id'], $total, 'card', $context['fingerprint']);
            $paymentStatus = $result['status'];
            $receiptUrl = $result['receipt_url'];
            $bankTransferDetails = null;
        }

        // Create order + items in a transaction
        try {
            $order = DB::transaction(function () use (
                $validated, $totals, $orderNumber, $subtotal, $shipping,
                $discountAmount, $taxAmount, $total, $paymentStatus, $authenticatedCustomer, $receiptUrl, $bankTransferDetails,
                $attemptHash, $requestHash, $shopping
            ) {
                if ($totals['coupon']) {
                    $totals['coupon']->increment('used_count');
                }

                $order = Order::create([
                    'order_number' => $orderNumber,
                    'customer_name' => $validated['customer_name'],
                    'customer_email' => $validated['customer_email'],
                    'customer_phone' => $validated['customer_phone'] ?? null,
                    'company_name' => $validated['shipping_company_name'] ?? null,
                    'shipping_address' => $validated['shipping_address'],
                    'shipping_address_line1' => $validated['shipping_address_line1'] ?? null,
                    'shipping_address_line2' => $validated['shipping_address_line2'] ?? null,
                    'shipping_city' => $validated['shipping_city'] ?? null,
                    'shipping_postcode' => $validated['shipping_postcode'] ?? null,
                    'shipping_county' => $validated['shipping_county'] ?? null,
                    'shipping_country' => $validated['shipping_country'] ?? 'United Kingdom',
                    'billing_address' => $validated['billing_address'],
                    'billing_address_line1' => $validated['billing_address_line1'] ?? null,
                    'billing_address_line2' => $validated['billing_address_line2'] ?? null,
                    'billing_city' => $validated['billing_city'] ?? null,
                    'billing_postcode' => $validated['billing_postcode'] ?? null,
                    'billing_county' => $validated['billing_county'] ?? null,
                    'billing_country' => $validated['billing_country'] ?? null,
                    'payment_method' => $validated['payment_method'],
                    'bank_transfer_details' => $bankTransferDetails,
                    'bank_transfer_attempt_hash' => $attemptHash,
                    'bank_transfer_request_hash' => $requestHash,
                    'notes' => $validated['notes'] ?? null,
                    'shipping_metadata' => [
                        'fulfilment_method' => $validated['fulfilment_method'] ?? 'delivery',
                        'selected_delivery_option' => $totals['shipping_option'],
                    ],
                    'shipping_provider' => $totals['shipping_option']['provider'] ?? null,
                    'shipping_carrier' => $totals['shipping_option']['carrier'] ?? null,
                    'shipping_service' => $totals['shipping_option']['service'] ?? null,
                    'subtotal' => $subtotal,
                    'shipping' => $shipping,
                    'discount_amount' => $discountAmount,
                    'tax_amount' => $taxAmount,
                    'total' => $total,
                    'coupon_code' => $validated['coupon_code'] ?? null,
                    'customer_id' => $authenticatedCustomer?->id ?? null,
                    'status' => 'pending',
                    'payment_status' => $paymentStatus,
                    'stripe_payment_intent_id' => $validated['stripe_payment_intent_id'] ?? null,
                    'stripe_receipt_url' => $receiptUrl,
                ]);

                // Untrusted marketing metadata never participates in payment verification,
                // checkout retries, prices or fulfilment. Only the first placement can set it.
                if (is_array($shopping) && ($shopping['consent'] ?? false) === true
                    && in_array($shopping['source'] ?? null, ['google_free', 'google_ads_shopping'], true)) {
                    $order->order_attribution = $shopping['source'];
                    $order->saveQuietly();
                    $click = $shopping['gclid'] ?? null;
                    if ($order->order_attribution === 'google_ads_shopping' && is_string($click)
                        && preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $click)) {
                        DB::table('google_clicks')->insert([
                            'order_id' => $order->id, 'gclid' => Crypt::encryptString($click), 'created_at' => now(),
                        ]);
                    }
                }

                $snapshots = $this->inventory->reserveOrder($order, $totals['items']);
                foreach ($totals['items'] as $index => $item) {
                    OrderItem::create(($snapshots[$index] ?? []) + [
                        'order_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'product_name' => $item['product_name'],
                        'product_price' => $item['product_price'],
                        'quantity' => $item['quantity'],
                        'variant_details' => $item['variant_details'],
                    ]);

                    if (! isset($snapshots[$index])) {
                        $this->decrementProductStock((int) $item['product_id'], $item['variant_details'] ?? null, (int) $item['quantity']);
                    }
                }

                return $order;
            });

        } catch (UniqueConstraintViolationException $e) {
            // A parallel retry may have committed this payment first.
            $existing = $this->previousOrder($lookup, $requestHash);
            if ($existing) {
                return $existing;
            }
            throw $e;
        }

        // Send notification emails (outside transaction — non-critical)
        try {
            $this->sendAdminNotification($order);
        } catch (\Exception $e) {
            report($e);
        }
        $this->sendCustomerConfirmation($order);

        // Handle card save/detach
        if ($authenticatedCustomer && $paymentMethod === 'card') {
            $this->stripeVerifier->handlePostCheckoutCard(
                $authenticatedCustomer,
                $validated['stripe_payment_intent_id'],
                ! empty($validated['save_card'])
            );
        }

        return $order;
    }

    private function previousOrder(array $lookup, ?string $requestHash): ?Order
    {
        $order = Order::where($lookup)->first();
        if ($order && $requestHash !== null && ! hash_equals((string) $order->bank_transfer_request_hash, $requestHash)) {
            throw ValidationException::withMessages([
                'payment_attempt_id' => 'This checkout attempt has already been used for a different order. Please review your orders.',
            ]);
        }

        return $order;
    }

    /**
     * Generate a unique order number with collision retry.
     */
    private function generateOrderNumber(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = 'ORD-'.strtoupper(Str::random(8));
            if (! Order::where('order_number', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'ORD-'.strtoupper(Str::random(12));
    }

    /**
     * Send admin notification email about the new order.
     */
    private function sendAdminNotification(Order $order): void
    {
        $adminEmail = (string) (config('services.business_notification_email')
            ?: SiteSetting::where('key', 'contact_email')->value('value')
            ?: config('mail.from.address')
            ?: 'softwaredevelopment2181@gmail.com');

        $bankDetails = $order->bank_transfer_details;
        $bankSummary = $bankDetails
            ? "\n\nBank transfer pending. Payment reference: ".$bankDetails['reference']
                .(! empty($bankDetails['test_only']) ? "\nTest order only. No payment is due." : '')
            : '';

        Mail::to($adminEmail)->send(new AdminNotification(
            'New Order Received: '.$order->order_number,
            "A new order has been placed by {$order->customer_name} ({$order->customer_email}).\n\nOrder Number: {$order->order_number}\nTotal: £".number_format($order->total, 2).$bankSummary."\n\nCheck the admin panel for more details."
        ));
    }

    /**
     * Send order confirmation email to the customer.
     */
    private function sendCustomerConfirmation(Order $order): void
    {
        try {
            Mail::to($order->customer_email)->send(new CustomerOrderConfirmation($order));
        } catch (\Exception $e) {
            Log::error('Failed to send order confirmation email: '.$e->getMessage());
        }
    }

    private function decrementProductStock(int $productId, ?array $variantDetails, int $quantity): void
    {
        /** @var Product|null $product */
        $product = Product::lockForUpdate()->find($productId);
        if (! $product || ! $product->track_stock) {
            return;
        }

        $variants = collect($product->variants ?? [])->map(function ($variant) {
            return is_array($variant) ? $variant : null;
        })->filter()->values();

        $matchedVariant = ProductVariantResolver::resolveSelectedVariant($product, $variantDetails);
        if ($matchedVariant) {
            $updatedVariants = $variants->map(function (array $variant) use ($matchedVariant, $quantity) {
                if ($variant !== $matchedVariant) {
                    return $variant;
                }

                $currentStock = is_numeric($variant['stock'] ?? null) ? (int) $variant['stock'] : null;
                if ($currentStock === null) {
                    return $variant;
                }

                if ($currentStock < $quantity) {
                    throw ValidationException::withMessages(['items' => 'Insufficient stock. Please review your basket.']);
                }
                $variant['stock'] = $currentStock - $quantity;

                return $variant;
            })->all();

            $product->variants = $updatedVariants;
            $product->stock_quantity = collect($updatedVariants)
                ->pluck('stock')
                ->filter(fn ($stock) => $stock !== null && $stock !== '')
                ->sum(fn ($stock) => max(0, (int) $stock));
            $product->save();

            return;
        }

        if ($product->stock_quantity !== null) {
            if ($product->stock_quantity < $quantity) {
                throw ValidationException::withMessages(['items' => 'Insufficient stock. Please review your basket.']);
            }
            $product->decrement('stock_quantity', $quantity);
        }
    }
}
