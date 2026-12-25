<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsageDaily extends Model
{
    protected $table = 'usage_daily';

    protected $fillable = [
        'merchant_id',
        'customer_id',
        'subscription_period_id',
        'usage_date',
        'units',
    ];
}
