<?php

namespace App\Inventory;

use App\Services\StripeGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\PaymentIntent;

class CardHolds
{
    public function __construct(private InventoryReservations $reservations, private StripeGateway $gateway) {}

    public function active(string $intent): bool
    {
        return DB::table('inventory_holds')->where('intent_id', $intent)->where('status', 'held')->exists();
    }

    /** Never release on a local timer alone. A completed card may still need an order. */
    public function abandon(PaymentIntent $intent): PaymentIntent
    {
        if (! $this->active($intent->id) || ($intent->metadata->checkout_source ?? '') !== 'midia-metal'
            || $intent->payment_method_types !== ['card']) {
            return $intent;
        }
        if (in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
            $intent = $this->gateway->abandonIntent($intent->id);
        }
        if ($intent->status === 'canceled') {
            $this->reservations->releaseCancelledIntent($intent->id);
        }

        return $intent;
    }

    public function expire(): int
    {
        $unresolved = 0;
        $expired = DB::table('inventory_holds')->where('status', 'held')
            ->where('expires_at', '<=', now())->whereNotNull('intent_id')
            ->orderBy('expires_at')->limit(30)->get(['id', 'intent_id'])->unique('intent_id');
        foreach ($expired as $hold) {
            try {
                $this->abandon($this->gateway->retrieveIntent($hold->intent_id));
            } catch (\Throwable) {
                // A timeout may mean cancellation succeeded. Re-read on the next pass.
            }
            if ($this->active($hold->intent_id)) {
                $unresolved++;
                Log::warning('Unresolved card stock hold. Check payment and order before release.', ['hold_id' => $hold->id]);
                DB::table('inventory_holds')->where('intent_id', $hold->intent_id)->where('status', 'held')
                    ->update(['expires_at' => now()->addMinutes(15), 'updated_at' => now()]);
            }
        }

        return $unresolved;
    }
}
