<?php

namespace App\Modules\Surveys\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pregunta de la encuesta de un alojamiento (se puntúa de 0 a 5).
 *
 * @property string $property_id
 * @property string $text
 * @property ?string $text_en
 * @property bool $active
 * @property int $sort
 */
class SurveyQuestion extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['active' => 'boolean', 'sort' => 'integer'];

    /** Texto en el idioma pedido (en inglés, si no está traducido, el español). */
    public function textIn(string $locale): string
    {
        return $locale === 'en' && $this->text_en ? $this->text_en : $this->text;
    }
}
