<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\UsageDaily;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class InvoiceGenerator
{
    public function __construct(
        private readonly BillingCalculator $calculator,
        private readonly BillingCycle $billingCycle,
    ) {}

    public function generateDue(Subscription $subscription): ?Invoice
    {
        return DB::transaction(function () use ($subscription): ?Invoice {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($subscription->status !== 'active' || $subscription->current_period_end->isFuture()) {
                return null;
            }

            $cycleStart = $subscription->current_period_start;
            $cycleEnd = $subscription->current_period_end;
            $existing = Invoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $cycleStart)
                ->where('period_end', $cycleEnd)
                ->first();

            if ($existing) {
                return $existing;
            }

            $details = $this->calculateCycle($subscription, $cycleStart, $cycleEnd, $cycleEnd);
            if (!$details) {
                return null;
            }

            $invoice = Invoice::query()->create([
                'merchant_id' => $subscription->merchant_id,
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'period_start' => $cycleStart,
                'period_end' => $cycleEnd,
                'base_amount_cents' => $details['base_total'],
                'overage_amount_cents' => $details['overage_total'],
                'total_amount_cents' => $details['base_total'] + $details['overage_total'],
                'status' => 'issued',
            ]);

            $this->storeLines($invoice, $details['lines']);

            $lastPeriod = $details['last_period'];
            $lastPeriod->update(['ends_at' => $cycleEnd]);
            $nextEnd = $this->billingCycle->next(CarbonImmutable::instance($cycleEnd), $subscription->billing_cycle);
            $subscription->update([
                'current_period_start' => $cycleEnd,
                'current_period_end' => $nextEnd,
            ]);

            $subscription->periods()->create([
                'merchant_id' => $subscription->merchant_id,
                'customer_id' => $subscription->customer_id,
                'plan_id' => $lastPeriod->plan_id,
                'plan_name' => $lastPeriod->plan_name,
                'base_price_cents' => $lastPeriod->base_price_cents,
                'included_units' => $lastPeriod->included_units,
                'overage_rate_cents' => $lastPeriod->overage_rate_cents,
                'starts_at' => $cycleEnd,
            ]);

            return $invoice->load('lines');
        });
    }

    public function generatePending(Invoice $invoice): ?Invoice
    {
        return DB::transaction(function () use ($invoice): ?Invoice {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($invoice->subscription_id);
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($invoice->status !== 'pending') {
                return $invoice->load('lines');
            }

            $cycleStart = CarbonImmutable::parse($invoice->period_start);
            $cycleEnd = CarbonImmutable::parse($invoice->period_end);
            $prorationEnd = $invoice->proration_period_end
                ? CarbonImmutable::parse($invoice->proration_period_end)
                : $cycleEnd;
            $details = $this->calculateCycle($subscription, $cycleStart, $cycleEnd, $prorationEnd);

            if (!$details) {
                return null;
            }

            $invoice->update([
                'base_amount_cents' => $details['base_total'],
                'overage_amount_cents' => $details['overage_total'],
                'total_amount_cents' => $details['base_total'] + $details['overage_total'],
                'status' => 'issued',
            ]);
            $this->storeLines($invoice, $details['lines']);

            return $invoice->load('lines');
        });
    }

    /**
     * @return array{
     *     lines: list<array{
     *         subscription_period_id: int,
     *         plan_name: string,
     *         base_amount_cents: int,
     *         included_units: int,
     *         usage_units: int,
     *         overage_units: int,
     *         overage_amount_cents: int
     *     }>,
     *     base_total: int,
     *     overage_total: int,
     *     last_period: SubscriptionPeriod
     * }|null
     */
    private function calculateCycle(
        Subscription $subscription,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
        CarbonImmutable $prorationEnd,
    ): ?array {
        $periods = SubscriptionPeriod::query()
            ->where('subscription_id', $subscription->id)
            ->where('starts_at', '<', $cycleEnd)
            ->where(function ($query) use ($cycleStart) {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $cycleStart);
            })
            ->orderBy('starts_at')
            ->get();

        if (UsageEvent::query()
            ->whereIn('subscription_period_id', $periods->pluck('id'))
            ->whereNull('aggregated_at')
            ->exists()) {
            return null;
        }

        $cycleSeconds = $cycleStart->diffInSeconds($prorationEnd);
        if ($cycleSeconds <= 0) {
            throw new \LogicException("Subscription {$subscription->id} has an invalid billing period.");
        }

        $lines = [];
        $baseTotal = 0;
        $overageTotal = 0;
        $lastPeriod = null;

        foreach ($periods as $period) {
            $segmentStart = $period->starts_at->greaterThan($cycleStart) ? $period->starts_at : $cycleStart;
            $periodEnd = $period->ends_at ?? $cycleEnd;
            $segmentEnd = $periodEnd->lessThan($cycleEnd) ? $periodEnd : $cycleEnd;
            $segmentSeconds = max(0, $segmentStart->diffInSeconds($segmentEnd));
            $usage = (int) UsageDaily::query()
                ->where('subscription_period_id', $period->id)
                ->whereBetween('usage_date', [
                    $segmentStart->toDateString(),
                    $segmentEnd->toDateString(),
                ])
                ->sum('units');
            $calculation = $this->calculator->calculate(
                (int) $period->base_price_cents,
                (int) $period->included_units,
                (int) $period->overage_rate_cents,
                $usage,
                $segmentSeconds,
                $cycleSeconds,
            );
            $lines[] = [
                'subscription_period_id' => $period->id,
                'plan_name' => $period->plan_name,
                'base_amount_cents' => $calculation['base_amount_cents'],
                'included_units' => $calculation['included_units'],
                'usage_units' => $usage,
                'overage_units' => $calculation['overage_units'],
                'overage_amount_cents' => $calculation['overage_amount_cents'],
            ];
            $baseTotal += $calculation['base_amount_cents'];
            $overageTotal += $calculation['overage_amount_cents'];
            $lastPeriod = $period;
        }

        if (!$lastPeriod) {
            throw new \LogicException("Subscription {$subscription->id} has no billing plan period.");
        }

        return [
            'lines' => $lines,
            'base_total' => $baseTotal,
            'overage_total' => $overageTotal,
            'last_period' => $lastPeriod,
        ];
    }

    /**
     * @param list<array{
     *     subscription_period_id: int,
     *     plan_name: string,
     *     base_amount_cents: int,
     *     included_units: int,
     *     usage_units: int,
     *     overage_units: int,
     *     overage_amount_cents: int
     * }> $lines
     */
    private function storeLines(Invoice $invoice, array $lines): void
    {
        foreach ($lines as $line) {
            $invoice->lines()->create($line);
        }
    }
}
