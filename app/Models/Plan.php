<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Plan extends Model
{
    protected $fillable = [
        'merchant_id',
        'name',
        'base_price_cents',
        'billing_cycle',
        'included_units',
        'overage_rate_cents',
    ];

    protected static function booted(): void
    {
        static::saved(fn (Plan $plan) => Cache::forget("plan-pricing:{$plan->id}"));
        static::deleted(fn (Plan $plan) => Cache::forget("plan-pricing:{$plan->id}"));
    }

    public function pricingSnapshot(): array
    {
        return Cache::remember("plan-pricing:{$this->id}", now()->addMinutes(10), fn () => [
            'plan_id' => $this->id,
            'plan_name' => $this->name,
            'base_price_cents' => (int) $this->base_price_cents,
            'billing_cycle' => $this->billing_cycle,
            'included_units' => (int) $this->included_units,
            'overage_rate_cents' => (int) $this->overage_rate_cents,
        ]);
    }
}
