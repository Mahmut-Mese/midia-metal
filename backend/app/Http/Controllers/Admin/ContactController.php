<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RefundStripePayment;
use App\Models\ContactMessage;
use App\Services\CustomerOrderRequestNotificationService;
use App\Services\CustomerOrderStatusNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function __construct(
        private CustomerOrderRequestNotificationService $orderRequestNotifications,
        private CustomerOrderStatusNotificationService $orderStatusNotifications,
    ) {}

    public function index(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:200', 'read' => 'nullable|boolean', 'message_type' => 'nullable|in:all,contact,order_request']);
        $query = ContactMessage::query()->with('order:id,order_number');

        if ($request->search) {
            $search = $request->search;
            $query->where(function ($innerQuery) use ($search) {
                $innerQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhereHas('order', function ($orderQuery) use ($search) {
                        $orderQuery->where('order_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('message_type') && $request->message_type !== 'all') {
            $query->where(function ($typeQuery) use ($request) {
                $typeQuery->where('message_type', $request->message_type);
                if ($request->message_type === 'contact') {
                    $typeQuery->orWhereNull('message_type');
                }
            });
        }

        if ($request->filled('read')) {
            $query->where('read', $request->boolean('read'));
        } elseif ($request->boolean('unread_only')) {
            $query->where('read', false);
        }

        return response()->json($query->latest()->orderByDesc('id')->paginate(15));
    }

    public function show(ContactMessage $contactMessage)
    {
        $contactMessage->update(['read' => true]);

        return response()->json($contactMessage->load('order:id,order_number'));
    }

    public function markRead(ContactMessage $contactMessage)
    {
        $contactMessage->update(['read' => true]);

        return response()->json($contactMessage->load('order:id,order_number'));
    }

    public function updateMessageStatus(Request $request, ContactMessage $contactMessage): JsonResponse
    {
        if ($contactMessage->message_type === 'order_request') {
            return response()->json(['message' => 'Order requests use the request review workflow.'], 422);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,in_progress,resolved',
        ]);

        $contactMessage->update(['request_status' => $validated['status']]);

        return response()->json($contactMessage->load('order:id,order_number'));
    }

    public function destroy(ContactMessage $contactMessage)
    {
        $contactMessage->delete();

        return response()->json(['message' => 'Message deleted']);
    }

    public function updateRequestStatus(Request $request, ContactMessage $contactMessage): JsonResponse
    {
        $validated = $request->validate([
            'request_status' => 'required|in:pending,approved,rejected',
        ]);

        if ($contactMessage->message_type !== 'order_request') {
            return response()->json(['message' => 'Only order requests can be reviewed.'], 422);
        }

        $order = $contactMessage->order;
        $previousOrderStatus = $order?->status;
        $statusChanged = $contactMessage->request_status !== $validated['request_status'];
        $manualBankTransfer = $order?->isManualBankTransfer();
        if (
            $order &&
            $validated['request_status'] === 'approved' &&
            $contactMessage->request_type === 'cancel_refund' &&
            $order->payment_status === 'paid' &&
            ! $order->stripe_payment_intent_id &&
            ! $manualBankTransfer
        ) {
            return response()->json([
                'message' => 'This paid order has no Stripe payment attached, so an automatic refund cannot be started.',
            ], 422);
        }

        $contactMessage->update([
            'request_status' => $validated['request_status'],
            'read' => true,
            'reviewed_at' => now(),
        ]);

        if ($order && $validated['request_status'] === 'approved') {
            $order->status = 'cancelled';

            if ($contactMessage->request_type === 'cancel_refund' && $order->payment_status === 'paid') {
                $order->payment_status = $manualBankTransfer ? 'manual_refund_pending' : 'refund_pending';
            }

            // Commit the cancellation and the stock release together.
            $order->saveOrFail();

            if ($order->status !== $previousOrderStatus) {
                $this->orderStatusNotifications->send($order, (string) $previousOrderStatus);
            }

            if (
                $contactMessage->request_type === 'cancel_refund' &&
                $order->payment_status === 'refund_pending' &&
                $order->stripe_payment_intent_id
            ) {
                RefundStripePayment::dispatchAfterResponse($contactMessage->id);
            }
        }

        if ($statusChanged) {
            $event = $validated['request_status'] === 'rejected'
                ? 'request_rejected'
                : ($contactMessage->request_type === 'cancel_refund'
                    && $order?->payment_status === 'manual_refund_pending'
                    ? 'manual_refund_pending'
                    : 'request_approved');
            $this->orderRequestNotifications->sendForRequest($contactMessage, $event);
        }

        return response()->json($contactMessage->load('order:id,order_number,status,payment_status'));
    }
}
