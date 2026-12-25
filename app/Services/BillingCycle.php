<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

class BillingCycle
{
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function bounds(CarbonImmutable $date, string $cycle): array
    {
        return match ($cycle) {
            'ten_minutes' => [$date, $date->addMinutes(10)],
            'daily' => [$date->startOfDay(), $date->startOfDay()->addDay()],
            'weekly' => [
                $date->startOfWeek(CarbonInterface::MONDAY),
                $date->startOfWeek(CarbonInterface::MONDAY)->addWeek(),
            ],
            'monthly' => [$date->startOfMonth(), $date->startOfMonth()->addMonthNoOverflow()],
            'yearly' => [$date->startOfYear(), $date->startOfYear()->addYear()],
            default => throw new InvalidArgumentException("Unsupported billing cycle: {$cycle}"),
        };
    }

    public function next(CarbonImmutable $date, string $cycle): CarbonImmutable
    {
        return match ($cycle) {
            'ten_minutes' => $date->addMinutes(10),
            'daily' => $date->addDay(),
            'weekly' => $date->addWeek(),
            'monthly' => $date->addMonthNoOverflow(),
            'yearly' => $date->addYear(),
            default => throw new InvalidArgumentException("Unsupported billing cycle: {$cycle}"),
        };
    }
}
