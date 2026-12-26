<?php

namespace App\Http\Controllers\Admin;

use App\Channels\DispatchBlocked;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminOrderResource;
use App\Models\Order;
use App\Shipping\DpdPickupOrders;
use App\Shipping\DpdPickupService;
use App\Shipping\PalletwaysDraft;
use App\Shipping\ShippingManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OrderShippingController extends Controller
{
    public function __construct(private ShippingManager $shippingManager) {}

    public function markDpdReady(Request $request, Order $order, DpdPickupOrders $pickupOrders)
    {
        $request->validate(['payment_received' => $order->order_channel === 'website' ? 'sometimes|boolean' : 'missing']);
        try {
            $pickupOrders->markReady($order, $request->boolean('payment_received') ? (int) $request->user()->id : null);
        } catch (ConflictHttpException|DispatchBlocked $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $order->order_channel === 'website' ? $e->getMessage()
                : 'Unable to mark ready. Refresh the order and check the marketplace shipment.'], 422);
        }

        return response()->json(['order' => new AdminOrderResource($order->fresh(['items', 'customerRequests']))]);
    }

    public function cancelDpdPickup(Request $request, Order $order, DpdPickupService $service)
    {
        $input = $request->validate([
            'expected_status' => 'required|string|in:ready,failed,booked',
            'reference' => 'nullable|string|max:255',
        ]);
        try {
            $service->cancel($order, $input['expected_status'], $input['reference'] ?? null);
        } catch (LockTimeoutException|ConflictHttpException|DispatchBlocked $e) {
            return response()->json(['message' => $e instanceof LockTimeoutException ? 'A collection update is in progress. Refresh the order and try again.' : $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $order->order_channel === 'website' ? $e->getMessage()
                : 'Cancellation could not be confirmed. Refresh the order and check the collection in MyDPD.'], 422);
        }

        return response()->json(['order' => new AdminOrderResource($order->fresh(['items', 'customerRequests']))]);
    }

    public function createLabel(Request $request, Order $order)
    {
        if ($order->isClickAndCollect()) {
            return response()->json([
                'message' => 'Shipping labels are not available for click & collect orders.',
            ], 422);
        }

        $request->validate(['palletways_draft' => 'sometimes|boolean', 'dpd_test_labels_only' => 'sometimes|boolean']);
        try {
            $updatedOrder = $this->shippingManager->createLabel($order, $request->boolean('palletways_draft'), $request->boolean('dpd_test_labels_only'));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Please try again shortly.'], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return new AdminOrderResource($updatedOrder);
    }

    public function refreshTracking(Order $order)
    {
        if ($order->isClickAndCollect()) {
            return response()->json([
                'message' => 'Tracking refresh is not available for click & collect orders.',
            ], 422);
        }

        try {
            $updatedOrder = $this->shippingManager->refreshTracking($order);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Please try again shortly.'], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return new AdminOrderResource($updatedOrder);
    }

    public function confirmTuffnells(Request $request, Order $order)
    {
        $input = $request->validate([
            'tracking_number' => ['required_without:find_by_reference', 'string', 'max:50', 'regex:/^TN[A-Z0-9]+$/iD'],
            'find_by_reference' => ['sometimes', 'accepted', 'prohibits:tracking_number'],
        ]);
        try {
            $number = isset($input['tracking_number']) ? strtoupper($input['tracking_number']) : null;
            $updated = $this->shippingManager->confirmTuffnells($order, $number);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Please try again shortly.'], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return new AdminOrderResource($updated);
    }

    public function voidShipment(Request $request, Order $order)
    {
        $validated = $request->validate(['carrier' => 'nullable|string|in:dpd,palletways,tuffnells']);
        if ($order->isClickAndCollect()) {
            return response()->json([
                'message' => 'Void is not available for click & collect orders.',
            ], 422);
        }

        if (! $order->shipping_shipment_id && empty(data_get($order->shipping_metadata, 'shipments'))) {
            return response()->json([
                'message' => 'No shipping label has been created for this order.',
            ], 422);
        }

        try {
            $updatedOrder = $this->shippingManager->voidShipment($order, $validated['carrier'] ?? null);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Please try again shortly.'], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return new AdminOrderResource($updatedOrder);
    }

    public function managePalletwaysDraft(Request $request, Order $order, PalletwaysDraft $draft)
    {
        $input = $request->validate([
            'reference' => 'required|string|max:100',
            'action' => 'required|string|in:check,confirm,delete',
            'delete_version' => 'sometimes|prohibited_unless:action,delete|integer|min:0',
            'shipment_id' => 'prohibited',
        ]);
        try {
            $state = $draft->run($order, $input['reference'], $input['action'], (int) $request->user()->id,
                isset($input['delete_version']) ? (int) $input['delete_version'] : null);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Refresh the order.'], 409);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'state' => $state,
            'order' => new AdminOrderResource($order->fresh(['items', 'customerRequests'])),
        ]);
    }

    public function retrievePalletwaysLabels(Request $request, Order $order)
    {
        if ($order->isClickAndCollect()) {
            return response()->json(['message' => 'Shipping labels are not available for click & collect orders.'], 422);
        }
        $request->validate(['force_refresh' => 'sometimes|boolean']);
        try {
            $updatedOrder = $this->shippingManager->retrievePalletwaysLabels($order, $request->boolean('force_refresh'));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Please try again shortly.'], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return new AdminOrderResource($updatedOrder);
    }

    public function downloadLabel(Request $request, Order $order)
    {
        $records = data_get($order->shipping_metadata, 'shipments', []);
        $shipment = null;
        if ($request->has('shipment')) {
            $validated = $request->validate(['shipment' => 'required|integer|min:0']);
            $shipment = $records[$validated['shipment']] ?? null;
            if (! is_array($shipment)) {
                return response()->json(['message' => 'Shipping label not found'], 404);
            }
        } elseif ($records) {
            $shipment = collect($records)->first(fn ($record) => ($record['status'] ?? '') !== 'voided'
                && (! empty($record['label_path']) || ! empty($record['label_url'])));
        }
        if (($shipment['status'] ?? '') === 'voided') {
            return response()->json(['message' => 'Shipping label cancelled'], 404);
        }
        if ($shipment) {
            $path = $shipment['label_path'] ?? '';
            $disk = $shipment['label_disk'] ?? 'local';
            if (in_array($disk, ['local', 'public'], true) && (str_starts_with($path, 'shipping/labels/') || str_starts_with($path, 'shipping-labels/')) && Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->download($path, basename($path));
            }
            $url = $shipment['label_url'] ?? '';
            if (preg_match('/^https:\/\//i', $url)) {
                return redirect()->away($url);
            }

            return response()->json(['message' => 'Shipping label not found'], 404);
        }
        $path = $this->resolveLabelPath($order);
        $disk = data_get($order->shipping_metadata, 'label_disk', 'public');
        if ($path && in_array($disk, ['local', 'public'], true) && Storage::disk($disk)->exists($path)) {
            $filename = basename($path);

            return Storage::disk($disk)->download($path, $filename);
        }

        $externalUrl = (string) ($order->shipping_label_url ?? '');
        if ($externalUrl !== '' && preg_match('/^https?:\/\//i', $externalUrl)) {
            return redirect()->away($externalUrl);
        }

        return response()->json(['message' => 'Shipping label not found'], 404);
    }

    private function resolveLabelPath(Order $order): ?string
    {
        $metaPath = data_get($order->shipping_metadata, 'label_path');
        if (is_string($metaPath) && $metaPath !== '') {
            return $metaPath;
        }

        $url = (string) ($order->shipping_label_url ?? '');
        if ($url === '') {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (! $path || ! is_string($path)) {
            return null;
        }

        $storagePrefix = '/storage/';
        $pos = strpos($path, $storagePrefix);
        if ($pos === false) {
            return null;
        }

        $relative = substr($path, $pos + strlen($storagePrefix));

        return $relative !== '' ? $relative : null;
    }
}
