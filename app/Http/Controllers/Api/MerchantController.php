<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MerchantController extends Controller
{
    public function storePlan(Request $request, Merchant $merchant): JsonResponse
    {
        $billingCycles = ['daily', 'weekly', 'monthly', 'yearly'];
        if (app()->environment('local', 'testing')) {
            $billingCycles[] = 'ten_minutes';
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'base_price_cents' => ['required', 'integer', 'min:0'],
            'billing_cycle' => ['required', Rule::in($billingCycles)],
            'included_units' => ['required', 'integer', 'min:0'],
            'overage_rate_cents' => ['required', 'integer', 'min:0'],
        ]);

        return response()->json($merchant->plans()->create($data), 201);
    }

    public function plans(Merchant $merchant): JsonResponse
    {
        return response()->json($merchant->plans()
            ->orderBy('name')
            ->get(['id', 'name', 'base_price_cents', 'billing_cycle', 'included_units', 'overage_rate_cents']));
    }

    public function storeCustomer(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('customers', 'email')->where('merchant_id', $merchant->id),
            ],
        ]);

        return response()->json($merchant->customers()->create($data), 201);
    }

    public function customers(Merchant $merchant): JsonResponse
    {
        return response()->json($merchant->customers()
            ->orderBy('name')
            ->get(['id', 'name', 'email']));
    }

    public function storeSubscription(Request $request, Merchant $merchant, SubscriptionManager $subscriptions): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => [
                'required',
                Rule::exists('customers', 'id')->where('merchant_id', $merchant->id),
            ],
            'plan_id' => [
                'required',
                Rule::exists('plans', 'id')->where('merchant_id', $merchant->id),
            ],
        ]);

        $customer = Customer::query()->findOrFail($data['customer_id']);
        $plan = Plan::query()->findOrFail($data['plan_id']);
        $subscription = $subscriptions->subscribe($customer, $plan);

        return response()->json($subscription, 201);
    }

    public function changePlan(Request $request, Subscription $subscription, SubscriptionManager $subscriptions): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => [
                'required',
                Rule::exists('plans', 'id')->where('merchant_id', $subscription->merchant_id),
            ],
        ]);

        $plan = Plan::query()->findOrFail($data['plan_id']);

        return response()->json($subscriptions->changePlan($subscription, $plan), 200);
    }
}
