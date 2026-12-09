<?php

namespace App\Modules\Activity\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Una entrada del registro de actividad: quién, qué, sobre qué, cuándo y desde dónde. */
class ActivityLog extends Model
{
    use BelongsToTenant;

    protected $table = 'activity_log';

    public $timestamps = false;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['changes' => 'array', 'context' => 'array', 'created_at' => 'datetime'];
}
