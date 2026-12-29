<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin;
use App\Models\AdminUser;
use App\Models\Order;
use App\Security\AdminAudit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Require an assigned job for every protected action except account identification and logout. */
final class AdminJobAccess
{
    private const EDIT = ['index', 'show', 'store', 'update', 'destroy'];

    // Explicit controller actions keep new routes private until their data and effects are reviewed.
    private const ACTIONS = [
        'catalogue' => [
            Admin\ProductController::class => [...self::EDIT, 'recommendCode', 'categories', 'duplicate'],
            Admin\ProductCategoryController::class => self::EDIT,
            Admin\SalesChannelController::class => ['__invoke', 'checkConnection', 'listing'],
            Admin\UploadController::class => ['upload', 'video'],
        ],
        'fulfilment' => [
            Admin\OrderController::class => ['index', 'show', 'update', 'marketplaceCustomer', 'recordPalletwaysCancellation'],
            Admin\OrderShippingController::class => [
                'createLabel', 'downloadLabel', 'markDpdReady', 'cancelDpdPickup', 'refreshTracking',
                'confirmTuffnells', 'voidShipment', 'retrievePalletwaysLabels', 'managePalletwaysDraft',
            ],
            Admin\MarketplaceShippingController::class => ['update', 'download'],
        ],
        'content' => [
            Admin\BlogController::class => self::EDIT,
            Admin\ServiceController::class => self::EDIT,
            Admin\FaqController::class => self::EDIT,
            Admin\SettingsController::class => ['heroSlides', 'storeHeroSlide', 'updateHeroSlide', 'destroyHeroSlide'],
            Admin\UploadController::class => ['upload', 'video'],
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user();
        $route = $request->route();
        // Never log a resolved URL, search query, order reference, request body or response body.
        $context = ['route' => $route->uri(), 'method' => $request->method()];
        $order = $route->parameter('order');
        if ($order instanceof Order) {
            $context['order_id'] = (int) $order->getKey();
        }
        $adminId = $admin instanceof AdminUser ? (int) $admin->getKey() : null;
        if (! $adminId || ! $this->allows($request, $admin->job_role)) {
            AdminAudit::record('admin.access_denied', $adminId, $context + ['status' => 403]);
            abort(403, 'Your assigned job does not allow this action.');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        AdminAudit::record('admin.access', $adminId, $context + ['status' => $response->getStatusCode()]);

        return $response;
    }

    private function allows(Request $request, ?string $job): bool
    {
        if ($job === 'manager') {
            return true;
        }
        $uses = $request->route()->getAction('uses');
        if (! is_string($uses)) {
            return false;
        }
        [$controller, $action] = Str::parseCallback($uses, '__invoke');
        if ($controller === Admin\AuthController::class && in_array($action, ['me', 'logout'], true)) {
            return true;
        }
        if (! in_array($action, self::ACTIONS[$job][$controller] ?? [], true)) {
            return false;
        }
        if ($controller === Admin\OrderController::class && $action === 'update') {
            return array_diff(array_keys($request->all()), ['notes', 'status']) === [];
        }
        // Payment overrides can release an unpaid bank transfer order for DPD collection.
        if ($controller === Admin\OrderShippingController::class && $action === 'markDpdReady') {
            return ! $request->has('payment_received');
        }

        return true;
    }
}
