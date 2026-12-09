<?php

namespace App\Modules\Housekeeping\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Hora prevista y observaciones de una unidad en el parte de un día. */
class HousekeepingNote extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
}
