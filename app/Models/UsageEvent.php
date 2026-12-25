<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsageEvent extends Model
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'subscription_period_id',
        'idempotency_key',
        'occurred_at',
        'quantity',
        'aggregated_at',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'aggregated_at' => 'immutable_datetime'];
    }
}
