<?php

namespace App\Http\Controllers\Admin;

use App\Channels\ChannelDrafts;
use App\Channels\DispatchBlocked;
use App\Channels\MarketplaceShipping;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminOrderResource;
use App\Models\Order;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Throwable;

final class MarketplaceShippingController extends Controller
{
    public function __construct(private MarketplaceShipping $shipping) {}

    public function update(Request $request, Order $order)
    {
        $this->authoriseOrder($order);
        $input = $request->validate([
            'action' => 'required|in:book,handover,check',
            'confirmed' => 'required_if:action,book,handover|accepted_if:action,book,handover',
            'tracking' => 'required_if:action,handover|string|max:96',
        ]);
        $actor = (int) $request->user()->id;
        try {
            match ($input['action']) {
                'book' => $this->shipping->book($order, $actor),
                'handover' => $this->shipping->handover($order, $actor, $input['tracking']),
                'check' => $this->shipping->reconcile($order),
            };
        } catch (DispatchBlocked $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'A shipping action is in progress. Refresh the order.'], 409);
        } catch (Throwable) {
            return response()->json(['message' => 'Unable to verify the shipment. Refresh and check the seller portal before continuing.'], 503);
        }

        return (new AdminOrderResource($order->fresh(['items', 'customerRequests'])))->response()->header('Cache-Control', 'private, no-store');
    }

    public function download(Order $order)
    {
        $this->authoriseOrder($order);
        try {
            $dispatch = $this->shipping->download($order);
        } catch (DispatchBlocked $e) {
            abort(409, $e->getMessage());
        }
        $file = ($dispatch->simulated ? 'SIMULATION-' : 'DPD-').$order->id.'.html';

        return response($dispatch->label, 200, [
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
            'Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authoriseOrder(Order $order): void
    {
        abort_unless(in_array($order->order_channel, ChannelDrafts::MARKETPLACES, true)
            && $order->fulfilment_owner === 'seller', 403, 'This order does not use seller dispatch.');
    }
}
