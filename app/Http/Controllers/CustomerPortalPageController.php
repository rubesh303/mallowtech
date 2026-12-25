<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Plan;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class CustomerPortalPageController extends Controller
{
    public function __invoke(): View
    {
        $customer = Customer::query()->with('merchant')
            ->findOrFail(Auth::guard('customer')->id());
        $subscription = $customer->subscriptions()
            ->where('status', 'active')
            ->latest('id')
            ->first();
        $currentPlanPeriod = $subscription?->periods()
            ->whereNull('ends_at')
            ->latest('starts_at')
            ->first();
        $plans = Plan::query()
            ->where('merchant_id', $customer->merchant_id)
            ->orderBy('name')
            ->get(['id', 'name', 'base_price_cents', 'billing_cycle', 'included_units', 'overage_rate_cents']);

        return view('customer-dashboard', compact('customer', 'subscription', 'currentPlanPeriod', 'plans'));
    }
}
