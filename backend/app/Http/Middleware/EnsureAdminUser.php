<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Models\Order;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof AdminUser) {
            abort(403, 'Admin access is required.');
        }

        if ($user->currentAccessToken() && ! $user->tokenCan('admin')) {
            abort(403, 'Admin access is required.');
        }

        $order = $request->route('order');
        if ($order instanceof Order && $order->order_channel !== 'website'
            && (! $request->isMethod('GET') || $request->is('*/shipping/*'))) {
            abort(403, 'Manage marketplace orders in the seller portal.');
        }

        return $next($request);
    }
}
