<?php

namespace App\Services;

class BillingCalculator
{
    /**
     * @return array{base_amount_cents: int, included_units: int, overage_units: int, overage_amount_cents: int}
     */
    public function calculate(
        int $basePriceCents,
        int $includedUnits,
        int $overageRateCents,
        int $usageUnits,
        int $segmentSeconds,
        int $cycleSeconds,
    ): array {
        if (
            $basePriceCents < 0
            || $includedUnits < 0
            || $overageRateCents < 0
            || $usageUnits < 0
            || $segmentSeconds < 0
            || $cycleSeconds <= 0
        ) {
            throw new \InvalidArgumentException('Billing durations and usage must be non-negative.');
        }

        $baseAmount = (int) round($basePriceCents * $segmentSeconds / $cycleSeconds, 0, PHP_ROUND_HALF_UP);
        $proratedIncludedUnits = (int) floor($includedUnits * $segmentSeconds / $cycleSeconds);
        $overageUnits = max(0, $usageUnits - $proratedIncludedUnits);

        return [
            'base_amount_cents' => $baseAmount,
            'included_units' => $proratedIncludedUnits,
            'overage_units' => $overageUnits,
            'overage_amount_cents' => $overageUnits * $overageRateCents,
        ];
    }
}
