<?php

namespace App\Models;

use App\Inventory\InventoryReservations;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'order_number',
        'customer_name',
        'customer_email',
        'customer_phone',
        'shipping_address',
        'shipping_address_line1',
        'shipping_address_line2',
        'shipping_city',
        'shipping_postcode',
        'shipping_county',
        'shipping_country',
        'billing_address',
        'billing_address_line1',
        'billing_address_line2',
        'billing_city',
        'billing_postcode',
        'billing_county',
        'billing_country',
        'status',
        'subtotal',
        'shipping',
        'total',
        'payment_method',
        'bank_transfer_details',
        'bank_transfer_attempt_hash',
        'bank_transfer_request_hash',
        'payment_status',
        'refunded_amount',
        'stripe_payment_intent_id',
        'stripe_receipt_url',
        'notes',
        'tracking_number',
        'shipping_provider',
        'shipping_carrier',
        'shipping_service',
        'shipping_status',
        'shipping_shipment_id',
        'shipping_label_url',
        'shipping_tracking_url',
        'shipping_metadata',
        'coupon_code',
        'discount_amount',
        'tax_amount',
        'is_business',
        'company_name',
        'company_vat_number',
        'customer_id',
    ];

    protected $casts = [
        'placed_at' => 'datetime',
        'ship_by' => 'datetime',
        'refunded_amount' => 'decimal:2',
        'shipping_metadata' => 'array',
        'bank_transfer_details' => 'array',
    ];

    protected $hidden = ['dpdPickupOrder', 'bank_transfer_attempt_hash', 'bank_transfer_request_hash',
        'order_channel', 'order_attribution', 'external_order_ref', 'fulfilment_owner',
        'placed_at', 'ship_by', 'channel_exception', 'tracking_acknowledgement'];

    public function attributesToArray(): array
    {
        // Customer order endpoints serialize the model directly. Staff evidence
        // is returned separately by AdminOrderResource.
        $attributes = parent::attributesToArray();
        if (is_array($attributes['shipping_metadata'] ?? null)) {
            unset($attributes['shipping_metadata']['palletways_cancellation'], $attributes['shipping_metadata']['palletways_history'],
                $attributes['shipping_metadata']['tuffnells_booking']);
        }

        return $attributes;
    }

    public function isClickAndCollect(): bool
    {
        return ($this->shipping_metadata['fulfilment_method'] ?? $this->shipping_metadata['fulfillment_method'] ?? 'delivery') === 'click_collect';
    }

    public function isBankTransfer(): bool
    {
        return in_array(strtolower(trim((string) $this->payment_method)), ['bank_transfer', 'direct bank transfer'], true);
    }

    public function isManualBankTransfer(): bool
    {
        return ! $this->stripe_payment_intent_id && $this->isBankTransfer();
    }

    public function canConfirmBankPayment(): bool
    {
        return $this->isManualBankTransfer() && ($this->bank_transfer_details['provider'] ?? null) === 'manual'
            && $this->payment_status === 'pending'
            && in_array($this->status, ['pending', 'processing', 'ready_for_collection', 'shipped', 'delivered', 'collected'], true);
    }

    public function dpdPickupOrder(): HasOne
    {
        return $this->hasOne(DpdPickupOrder::class);
    }

    protected static function booted(): void
    {
        static::updated(function (Order $order) {
            if ($order->wasChanged('status') && in_array($order->status, ['shipped', 'delivered', 'collected', 'cancelled'], true)) {
                app(InventoryReservations::class)->finishOrder($order);
            }
        });

        static::saving(function (Order $order) {
            if ($order->payment_status === 'refunded') {
                $order->refunded_amount = $order->total;
            } elseif ($order->payment_status === 'partially_refunded'
                && ! $order->isDirty('refunded_amount') && (float) $order->refunded_amount <= 0) {
                // A manual status change alone cannot establish a refund amount.
                $order->refunded_amount = null;
            }
        });
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function customerRequests()
    {
        return $this->hasMany(ContactMessage::class)
            ->where('message_type', 'order_request')
            ->latest();
    }
}
