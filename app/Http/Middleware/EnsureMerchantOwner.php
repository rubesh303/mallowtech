<?php

namespace App\Http\Middleware;

use App\Models\Merchant;
use App\Models\Subscription;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureMerchantOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $merchant = $request->route('merchant');
        if (!$merchant instanceof Merchant) {
            $subscription = $request->route('subscription');
            $merchant = $subscription instanceof Subscription
                ? Merchant::query()->find($subscription->merchant_id)
                : null;
        }

        if (!$merchant || (int) $merchant->owner_user_id !== (int) Auth::guard('web')->id()) {
            abort(403, 'You do not manage this merchant.');
        }

        return $next($request);
    }
}
