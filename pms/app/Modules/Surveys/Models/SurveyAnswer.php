<?php

namespace App\Modules\Surveys\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Puntuación (0 a 5) de una pregunta, con su texto tal cual se preguntó.
 *
 * @property string $survey_id
 * @property ?string $question_id
 * @property string $question
 * @property int $score
 */
class SurveyAnswer extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['score' => 'integer'];
}
