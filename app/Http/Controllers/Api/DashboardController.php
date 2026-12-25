<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Models\UsageDaily;
use App\Services\BillingCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function show(Merchant $merchant, BillingCalculator $calculator): JsonResponse
    {
        $merchantId = $merchant->id;
        $now = CarbonImmutable::now();
        $monthStart = $now->startOfMonth()->toDateString();
        $today = $now->toDateString();
        $monthUsage = UsageDaily::query()
            ->where('usage_daily.merchant_id', $merchantId)
            ->join('customers', 'customers.id', '=', 'usage_daily.customer_id')
            ->whereBetween('usage_daily.usage_date', [$monthStart, $today])
            ->selectRaw('usage_daily.customer_id, customers.name as customer_name, SUM(usage_daily.units) as units')
            ->groupBy('usage_daily.customer_id', 'customers.name')
            ->orderByDesc('units')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'customer_id' => (int) $row->customer_id,
                'customer_name' => $row->customer_name,
                'units' => (int) $row->units,
            ]);

        $previousStart = $now->startOfMonth()->subMonthNoOverflow();
        $previousDays = min($now->day, $previousStart->daysInMonth);
        $previousEnd = $previousStart->addDays($previousDays - 1)->toDateString();
        $previousUsage = UsageDaily::query()
            ->where('merchant_id', $merchantId)
            ->whereBetween('usage_date', [$previousStart->toDateString(), $previousEnd])
            ->selectRaw('customer_id, SUM(units) as units')
            ->groupBy('customer_id')
            ->pluck('units', 'customer_id');
        $currentUsage = UsageDaily::query()
            ->where('merchant_id', $merchantId)
            ->whereBetween('usage_date', [$monthStart, $today])
            ->selectRaw('customer_id, SUM(units) as units')
            ->groupBy('customer_id')
            ->pluck('units', 'customer_id');

        $activeCustomers = Customer::query()
            ->where('merchant_id', $merchantId)
            ->whereHas('subscriptions', fn ($query) => $query->where('status', 'active'))
            ->get(['id', 'name']);
        $churnRisk = $activeCustomers
            ->filter(function ($customer) use ($previousUsage, $currentUsage): bool {
                $previous = (int) ($previousUsage[$customer->id] ?? 0);
                $current = (int) ($currentUsage[$customer->id] ?? 0);

                return $previous > 0 && $current < $previous / 2;
            })
            ->map(fn ($customer) => [
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'previous_period_units' => (int) $previousUsage[$customer->id],
                'current_period_units' => (int) ($currentUsage[$customer->id] ?? 0),
            ])
            ->values();

        $projectedOverageCents = 0;
        $subscriptions = Subscription::query()
            ->with('periods')
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->where('current_period_start', '<=', $now)
            ->where('current_period_end', '>', $now)
            ->get();

        $periodContexts = [];
        $activePlanCounts = [];
        foreach ($subscriptions as $subscription) {
            $cycleSeconds = $subscription->current_period_start->diffInSeconds($subscription->current_period_end);
            foreach ($subscription->periods as $period) {
                if (
                    $period->starts_at->greaterThanOrEqualTo($subscription->current_period_end)
                    || ($period->ends_at && $period->ends_at->lessThanOrEqualTo($subscription->current_period_start))
                ) {
                    continue;
                }

                $segmentStart = $period->starts_at->greaterThan($subscription->current_period_start)
                    ? $period->starts_at
                    : $subscription->current_period_start;
                $segmentEnd = $period->ends_at && $period->ends_at->lessThan($subscription->current_period_end)
                    ? $period->ends_at
                    : $subscription->current_period_end;
                $segmentSeconds = max(0, $segmentStart->diffInSeconds($segmentEnd));
                $calculation = $calculator->calculate(
                    (int) $period->base_price_cents,
                    (int) $period->included_units,
                    (int) $period->overage_rate_cents,
                    0,
                    $segmentSeconds,
                    $cycleSeconds,
                );
                $periodContexts[] = [
                    'subscription' => $subscription,
                    'period' => $period,
                    'segment_start' => $segmentStart,
                    'segment_end' => $segmentEnd,
                    'segment_seconds' => $segmentSeconds,
                    'cycle_seconds' => $cycleSeconds,
                    'included_units' => $calculation['included_units'],
                ];

                if (
                    $period->starts_at->lessThanOrEqualTo($now)
                    && (!$period->ends_at || $period->ends_at->greaterThan($now))
                ) {
                    $planLabel = $period->plan_name.' — '.$subscription->billing_cycle;
                    $activePlanCounts[$planLabel] = ($activePlanCounts[$planLabel] ?? 0) + 1;
                }
            }
        }

        $periodIds = collect($periodContexts)->pluck('period.id')->all();
        $usageByPeriod = $periodIds
            ? UsageDaily::query()
                ->whereIn('subscription_period_id', $periodIds)
                ->selectRaw('subscription_period_id, SUM(units) as units')
                ->groupBy('subscription_period_id')
                ->pluck('units', 'subscription_period_id')
            : collect();

        $cycleUsageByCustomer = [];
        $cycleAllowanceByCustomer = [];
        $currentCycleUsage = 0;
        $currentCycleAllowance = 0;
        $projectedOverageCents = 0;

        foreach ($periodContexts as $context) {
            $subscription = $context['subscription'];
            $period = $context['period'];
            $usage = (int) ($usageByPeriod[$period->id] ?? 0);
            $customerId = (int) $subscription->customer_id;
            $cycleUsageByCustomer[$customerId] = ($cycleUsageByCustomer[$customerId] ?? 0) + $usage;
            $cycleAllowanceByCustomer[$customerId] = ($cycleAllowanceByCustomer[$customerId] ?? 0) + $context['included_units'];
            $currentCycleUsage += $usage;
            $currentCycleAllowance += $context['included_units'];

            if (!$period->ends_at && $now->greaterThan($context['segment_start'])) {
                $elapsedSeconds = $context['segment_start']->diffInSeconds($now);
                $usage = (int) ceil($usage * $context['segment_seconds'] / max(1, $elapsedSeconds));
            }

            $projected = $calculator->calculate(
                (int) $period->base_price_cents,
                (int) $period->included_units,
                (int) $period->overage_rate_cents,
                $usage,
                $context['segment_seconds'],
                $context['cycle_seconds'],
            );
            $projectedOverageCents += $projected['overage_amount_cents'];
        }

        arsort($cycleUsageByCustomer);
        $topCycleCustomerIds = array_slice(
            array_keys(array_filter($cycleUsageByCustomer, fn (int $units) => $units > 0)),
            0,
            5,
        );
        $topCycleCustomerNames = $topCycleCustomerIds
            ? Customer::query()->whereIn('id', $topCycleCustomerIds)->pluck('name', 'id')
            : collect();
        $topCycleCustomers = collect($topCycleCustomerIds)->map(fn (int $customerId) => [
            'customer_id' => $customerId,
            'customer_name' => $topCycleCustomerNames[$customerId],
            'usage_units' => $cycleUsageByCustomer[$customerId],
            'included_units' => $cycleAllowanceByCustomer[$customerId] ?? 0,
            'allowance_percent' => ($cycleAllowanceByCustomer[$customerId] ?? 0) > 0
                ? (int) round($cycleUsageByCustomer[$customerId] * 100 / $cycleAllowanceByCustomer[$customerId])
                : null,
        ]);

        arsort($activePlanCounts);
        $activePlanSummary = $activePlanCounts ? array_key_first($activePlanCounts) : 'No active plan';

        $trendStart = $now->subDays(29)->startOfDay();
        $trendRows = UsageDaily::query()
            ->where('merchant_id', $merchantId)
            ->whereBetween('usage_date', [$trendStart->toDateString(), $today])
            ->selectRaw('usage_date, SUM(units) as units')
            ->groupBy('usage_date')
            ->pluck('units', 'usage_date');
        $dailyUsageTrend = [];
        for ($date = $trendStart; $date->lessThanOrEqualTo($now->startOfDay()); $date = $date->addDay()) {
            $dateKey = $date->toDateString();
            $dailyUsageTrend[] = ['date' => $dateKey, 'units' => (int) ($trendRows[$dateKey] ?? 0)];
        }

        return response()->json([
            'month_to_date_top_customers' => $monthUsage,
            'current_cycle_usage_units' => $currentCycleUsage,
            'current_cycle_included_units' => $currentCycleAllowance,
            'active_plan_summary' => $activePlanSummary,
            'top_cycle_customers' => $topCycleCustomers,
            'daily_usage_trend' => $dailyUsageTrend,
            'projected_overage_revenue_cents' => $projectedOverageCents,
            'churn_risk_customers' => $churnRisk,
            'usage_as_of' => $now->toIso8601String(),
        ]);
    }
}
