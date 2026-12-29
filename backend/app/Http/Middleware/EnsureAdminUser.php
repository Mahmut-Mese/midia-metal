<?php

namespace App\Http\Middleware;

use App\Channels\MarketplaceParcel;
use App\Models\AdminUser;
use App\Models\MarketplaceDispatch;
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

        $token = $user->currentAccessToken();
        if ($user->disabled_at || ! $token || ! in_array('admin', $token->abilities ?? [], true)
            || ! in_array('mfa', $token->abilities ?? [], true)
            || $user->mfa_last_step === null || $user->needsPasswordChange()) {
            abort(401, 'Sign in again with your authenticator.');
        }
        $order = $request->route('order');
        if ($order instanceof Order && $order->order_channel !== 'website'
            && ! $request->routeIs('admin.channel-dispatch', 'admin.channel-label')
            && (! $request->isMethod('GET') || $request->is('*/shipping/*'))) {
            abort_unless($request->routeIs('admin.dpd-pickup-ready', 'admin.dpd-pickup-cancel')
                && $this->hasSellerLabel($order), 403, 'This action is unavailable for this marketplace order.');
        }

        return $next($request);
    }

    private function hasSellerLabel(Order $order): bool
    {
        if ($order->status !== 'processing') {
            return false;
        }
        $dispatch = MarketplaceDispatch::whereKey($order->id)->where('state', 'labelled')
            ->whereNull('handed_over_at')->first(['channel', 'external_ref', 'account_key', 'simulated']);

        return $dispatch && app(MarketplaceParcel::class)->matches($order, $dispatch);
    }
}
