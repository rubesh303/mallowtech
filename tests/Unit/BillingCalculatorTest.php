<?php

namespace Tests\Unit;

use App\Services\BillingCalculator;
use App\Services\BillingCycle;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BillingCalculatorTest extends TestCase
{
    public function test_it_prorates_price_and_allowance_before_calculating_overage(): void
    {
        $result = (new BillingCalculator)->calculate(
            basePriceCents: 3100,
            includedUnits: 310,
            overageRateCents: 25,
            usageUnits: 200,
            segmentSeconds: 16 * 86400,
            cycleSeconds: 31 * 86400,
        );

        $this->assertSame([
            'base_amount_cents' => 1600,
            'included_units' => 160,
            'overage_units' => 40,
            'overage_amount_cents' => 1000,
        ], $result);
    }

    public function test_usage_at_or_below_included_units_has_no_overage(): void
    {
        $calculator = new BillingCalculator;

        $this->assertSame(0, $calculator->calculate(1000, 100, 5, 100, 100, 100)['overage_amount_cents']);
        $this->assertSame(0, $calculator->calculate(1000, 100, 5, 99, 100, 100)['overage_units']);
    }

    public function test_zero_price_and_allowance_still_charge_for_each_overage_unit(): void
    {
        $result = (new BillingCalculator)->calculate(0, 0, 7, 3, 100, 100);

        $this->assertSame(3, $result['overage_units']);
        $this->assertSame(21, $result['overage_amount_cents']);
    }

    public function test_daily_and_weekly_cycles_use_calendar_boundaries(): void
    {
        $cycles = new BillingCycle;
        $date = CarbonImmutable::parse('2026-12-24 15:30:00');

        [$dayStart, $dayEnd] = $cycles->bounds($date, 'daily');
        $this->assertSame('2026-12-24 00:00:00', $dayStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-25 00:00:00', $dayEnd->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-26 00:00:00', $cycles->next($dayEnd, 'daily')->format('Y-m-d H:i:s'));

        [$weekStart, $weekEnd] = $cycles->bounds($date, 'weekly');
        $this->assertSame('2026-12-21 00:00:00', $weekStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-28 00:00:00', $weekEnd->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-04 00:00:00', $cycles->next($weekEnd, 'weekly')->format('Y-m-d H:i:s'));
    }

    public function test_ten_minute_test_cycle_rolls_forward_from_its_start(): void
    {
        $cycles = new BillingCycle;
        $start = CarbonImmutable::parse('2026-12-24 19:03:00');
        [$cycleStart, $cycleEnd] = $cycles->bounds($start, 'ten_minutes');

        $this->assertSame('2026-12-24 19:03:00', $cycleStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-24 19:13:00', $cycleEnd->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-24 19:23:00', $cycles->next($cycleEnd, 'ten_minutes')->format('Y-m-d H:i:s'));
    }
}
