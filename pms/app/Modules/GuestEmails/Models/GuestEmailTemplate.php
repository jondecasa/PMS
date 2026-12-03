<?php

namespace App\Modules\GuestEmails\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Asunto y texto propios de un tipo de email en un idioma. */
class GuestEmailTemplate extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
}
