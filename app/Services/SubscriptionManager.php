<?php

namespace App\Services;

use App\Jobs\GenerateDueInvoices;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriptionManager
{
    public function __construct(private readonly BillingCycle $billingCycle) {}

    public function subscribe(Customer $customer, Plan $plan): Subscription
    {
        return DB::transaction(function () use ($customer, $plan): Subscription {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $plan = Plan::query()->findOrFail($plan->id);

            if ((int) $customer->merchant_id !== (int) $plan->merchant_id) {
                throw ValidationException::withMessages(['plan_id' => 'Choose a plan offered by this merchant.']);
            }
            if ($customer->subscriptions()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['customer_id' => 'Customer already has an active subscription.']);
            }

            $now = CarbonImmutable::now()->startOfSecond();
            [$cycleStart, $cycleEnd] = $this->billingCycle->bounds($now, $plan->billing_cycle);
            $pricing = $plan->pricingSnapshot();
            $subscription = Subscription::query()->create([
                'merchant_id' => $customer->merchant_id,
                'customer_id' => $customer->id,
                'billing_cycle' => $pricing['billing_cycle'],
                'status' => 'active',
                'current_period_start' => $cycleStart,
                'current_period_end' => $cycleEnd,
            ]);
            $subscription->periods()->create([
                'merchant_id' => $customer->merchant_id,
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
                'plan_name' => $pricing['plan_name'],
                'base_price_cents' => $pricing['base_price_cents'],
                'included_units' => $pricing['included_units'],
                'overage_rate_cents' => $pricing['overage_rate_cents'],
                'starts_at' => $now,
            ]);

            return $subscription->load('periods');
        });
    }

    public function changePlan(Subscription $subscription, Plan $plan): Subscription
    {
        $invoicePending = false;
        $updatedSubscription = DB::transaction(function () use ($subscription, $plan, &$invoicePending): Subscription {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $plan = Plan::query()->findOrFail($plan->id);

            if ($subscription->status !== 'active') {
                throw ValidationException::withMessages(['plan_id' => 'Only active subscriptions can change plans.']);
            }
            if ((int) $subscription->merchant_id !== (int) $plan->merchant_id) {
                throw ValidationException::withMessages(['plan_id' => 'Choose a plan offered by this merchant.']);
            }

            $now = CarbonImmutable::now()->startOfSecond();
            if ($now->greaterThanOrEqualTo($subscription->current_period_end)) {
                throw ValidationException::withMessages(['plan_id' => 'The current billing cycle has ended.']);
            }

            $currentPeriod = $subscription->periods()->whereNull('ends_at')->lockForUpdate()->firstOrFail();
            if ($now->lessThan($currentPeriod->starts_at)) {
                throw ValidationException::withMessages(['plan_id' => 'The plan change cannot precede the current plan period.']);
            }

            $pricing = $plan->pricingSnapshot();
            $currentPeriod->update(['ends_at' => $now]);

            if ($plan->billing_cycle !== $subscription->billing_cycle) {
                $cycleStart = $subscription->current_period_start;
                $hasElapsedPlanPeriod = $subscription->periods()
                    ->where('starts_at', '<', $now)
                    ->where(function ($query) use ($cycleStart) {
                        $query->whereNull('ends_at')->orWhere('ends_at', '>', $cycleStart);
                    })
                    ->exists();

                if ($hasElapsedPlanPeriod) {
                    Invoice::query()->firstOrCreate(
                        [
                            'subscription_id' => $subscription->id,
                            'period_start' => $cycleStart,
                            'period_end' => $now,
                        ],
                        [
                            'merchant_id' => $subscription->merchant_id,
                            'customer_id' => $subscription->customer_id,
                            'proration_period_end' => $subscription->current_period_end,
                            'base_amount_cents' => 0,
                            'overage_amount_cents' => 0,
                            'total_amount_cents' => 0,
                            'status' => 'pending',
                        ],
                    );
                    $invoicePending = true;
                }

                [$cycleStart, $cycleEnd] = $this->billingCycle->bounds($now, $plan->billing_cycle);
                $subscription->update([
                    'billing_cycle' => $plan->billing_cycle,
                    'current_period_start' => $cycleStart,
                    'current_period_end' => $cycleEnd,
                ]);
            }

            $subscription->periods()->create([
                'merchant_id' => $subscription->merchant_id,
                'customer_id' => $subscription->customer_id,
                'plan_id' => $plan->id,
                'plan_name' => $pricing['plan_name'],
                'base_price_cents' => $pricing['base_price_cents'],
                'included_units' => $pricing['included_units'],
                'overage_rate_cents' => $pricing['overage_rate_cents'],
                'starts_at' => $now,
            ]);

            return $subscription->fresh()->load('periods');
        });

        if ($invoicePending) {
            GenerateDueInvoices::dispatch()->afterCommit();
        }

        return $updatedSubscription;
    }
}
