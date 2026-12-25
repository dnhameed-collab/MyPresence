<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** Evaluasi ekskul per semester (diisi guru koordinator). */
class ExtracurricularEvaluation extends Model
{
    use BelongsToSchool;

    public const FIELDS = ['target', 'achievement', 'participation', 'accomplishment', 'obstacle', 'recommendation'];

    protected $fillable = ['extracurricular_id', 'academic_year', 'semester', 'target', 'achievement', 'participation', 'accomplishment', 'obstacle', 'recommendation', 'updated_by'];
}
