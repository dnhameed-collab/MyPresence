<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** Salinan jadwal KBM satu tahun ajaran yang dikosongkan saat Tutup Tahun Ajaran (bisa diunduh / dipulihkan saat dibatalkan). */
class ScheduleArchive extends Model
{
    use BelongsToSchool;

    protected $fillable = ['academic_year', 'academic_year_closure_id', 'semester_switch_id', 'count', 'rows'];

    protected function casts(): array
    {
        return ['rows' => 'array', 'count' => 'integer'];
    }
}
