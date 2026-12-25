<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPeriod extends Model
{
    protected $fillable = [
        'subscription_id',
        'merchant_id',
        'customer_id',
        'plan_id',
        'plan_name',
        'base_price_cents',
        'included_units',
        'overage_rate_cents',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }
}
