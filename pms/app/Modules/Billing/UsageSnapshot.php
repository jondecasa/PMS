<?php

namespace App\Modules\Billing;

use Illuminate\Database\Eloquent\Model;

/** Uso facturable de un cliente en un mes (en el directorio). */
class UsageSnapshot extends Model
{
    protected $connection = 'directory';
    protected $guarded = [];
    protected $casts = ['quote' => 'array', 'billable_units' => 'integer', 'properties' => 'integer', 'monthly_amount' => 'decimal:2'];
}
