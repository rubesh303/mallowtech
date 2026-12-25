<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'subscription_id',
        'period_start',
        'period_end',
        'proration_period_end',
        'base_amount_cents',
        'overage_amount_cents',
        'total_amount_cents',
        'status',
        'is_sample',
    ];

    protected function casts(): array
    {
        return [
            'is_sample' => 'boolean',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }
}
