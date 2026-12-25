<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageDaily;
use App\Services\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerPortalController extends Controller
{
    public function account(): JsonResponse
    {
        $customer = Customer::query()->findOrFail(Auth::guard('customer')->id());
        $subscription = $customer->subscriptions()
            ->where('status', 'active')
            ->latest('id')
            ->first();
        $currentPeriod = $subscription?->periods()
            ->whereNull('ends_at')
            ->latest('starts_at')
            ->first();
        $today = now()->toDateString();
        $cycleStart = $subscription?->current_period_start->toDateString();
        $periodIds = $subscription
            ? $subscription->periods()
                ->where('starts_at', '<', $subscription->current_period_end)
                ->where(function ($query) use ($subscription) {
                    $query->whereNull('ends_at')
                        ->orWhere('ends_at', '>', $subscription->current_period_start);
                })
                ->pluck('id')
            : collect();
        $dailyUsageQuery = UsageDaily::query()
            ->where('merchant_id', $customer->merchant_id)
            ->where('customer_id', $customer->id)
            ->whereIn('subscription_period_id', $periodIds);
        $usageUnits = $subscription
            ? (int) (clone $dailyUsageQuery)
                ->whereBetween('usage_date', [$cycleStart, $today])
                ->sum('units')
            : 0;
        $usageHistory = $subscription
            ? UsageDaily::query()
                ->where('merchant_id', $customer->merchant_id)
                ->where('customer_id', $customer->id)
                ->whereBetween('usage_date', [
                    now()->subDays(29)->toDateString(),
                    $today,
                ])
                ->selectRaw('usage_date, SUM(units) as units')
                ->groupBy('usage_date')
                ->orderBy('usage_date')
                ->get()
                ->map(fn (UsageDaily $daily) => [
                    'date' => $daily->usage_date,
                    'units' => (int) $daily->units,
                ])
                ->values()
            : collect();
        $invoices = Invoice::query()
            ->where('merchant_id', $customer->merchant_id)
            ->where('customer_id', $customer->id)
            ->whereIn('status', ['issued', 'sample'])
            ->with(['lines' => fn ($query) => $query->select([
                'id',
                'invoice_id',
                'plan_name',
                'base_amount_cents',
                'included_units',
                'usage_units',
                'overage_units',
                'overage_amount_cents',
            ])])
            ->orderByDesc('period_end')
            ->limit(12)
            ->get([
                'id',
                'period_start',
                'period_end',
                'base_amount_cents',
                'overage_amount_cents',
                'total_amount_cents',
                'status',
                'is_sample',
            ])
            ->map(fn (Invoice $invoice) => [
                'id' => $invoice->id,
                'period_start' => $invoice->period_start,
                'period_end' => $invoice->period_end,
                'base_amount_cents' => (int) $invoice->base_amount_cents,
                'overage_amount_cents' => (int) $invoice->overage_amount_cents,
                'total_amount_cents' => (int) $invoice->total_amount_cents,
                'status' => $invoice->status,
                'is_sample' => $invoice->is_sample,
                'lines' => $invoice->lines->map(fn ($line) => [
                    'plan_name' => $line->plan_name,
                    'base_amount_cents' => (int) $line->base_amount_cents,
                    'included_units' => (int) $line->included_units,
                    'usage_units' => (int) $line->usage_units,
                    'overage_units' => (int) $line->overage_units,
                    'overage_amount_cents' => (int) $line->overage_amount_cents,
                ])->values(),
            ]);

        return response()->json([
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'email' => $customer->email],
            'merchant' => ['id' => $customer->merchant_id, 'name' => $customer->merchant->name],
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'billing_cycle' => $subscription->billing_cycle,
                'period_start' => $subscription->current_period_start,
                'period_end' => $subscription->current_period_end,
                'plan_name' => $currentPeriod?->plan_name,
                'included_units' => (int) ($currentPeriod?->included_units ?? 0),
                'usage_units' => $usageUnits,
            ] : null,
            'daily_usage' => $usageHistory,
            'invoices' => $invoices,
        ]);
    }

    public function plans(): JsonResponse
    {
        $customer = Customer::query()->findOrFail(Auth::guard('customer')->id());
        $subscription = $customer->subscriptions()->where('status', 'active')->first();
        $plans = $customer->merchant->plans()
            ->orderBy('name')
            ->get(['id', 'name', 'base_price_cents', 'billing_cycle', 'included_units', 'overage_rate_cents']);

        return response()->json($plans);
    }

    public function subscribe(Request $request, SubscriptionManager $subscriptions): JsonResponse
    {
        $customer = Customer::query()->findOrFail(Auth::guard('customer')->id());
        $data = $request->validate([
            'plan_id' => ['required', Rule::exists('plans', 'id')->where('merchant_id', $customer->merchant_id)],
        ]);
        $plan = Plan::query()->findOrFail($data['plan_id']);

        return response()->json(['subscription' => $subscriptions->subscribe($customer, $plan)], 201);
    }

    public function changePlan(Request $request, SubscriptionManager $subscriptions): JsonResponse
    {
        $customer = Customer::query()->findOrFail(Auth::guard('customer')->id());
        $subscription = $customer->subscriptions()
            ->where('status', 'active')
            ->latest('id')
            ->first();
        if (!$subscription) {
            throw ValidationException::withMessages(['subscription' => 'Choose a plan before requesting a plan change.']);
        }

        $data = $request->validate([
            'plan_id' => ['required', Rule::exists('plans', 'id')->where('merchant_id', $customer->merchant_id)],
        ]);
        $plan = Plan::query()->findOrFail($data['plan_id']);

        return response()->json(['subscription' => $subscriptions->changePlan($subscription, $plan)]);
    }
}
