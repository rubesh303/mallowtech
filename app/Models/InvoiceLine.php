<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceLine extends Model
{
    protected $fillable = [
        'subscription_period_id',
        'plan_name',
        'base_amount_cents',
        'included_units',
        'usage_units',
        'overage_units',
        'overage_amount_cents',
    ];
}
