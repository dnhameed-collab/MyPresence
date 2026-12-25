<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Satu pertemuan ekskul = jurnal kegiatan + wadah presensi. */
class ExtracurricularSession extends Model
{
    use BelongsToSchool;

    public const OPEN = 'dibuka';

    public const DONE = 'selesai';

    public const VALID = 'tervalidasi';

    protected $fillable = ['extracurricular_id', 'academic_year', 'semester', 'date', 'number', 'starts_at', 'ends_at', 'place', 'topic', 'objective', 'method',
        'activity', 'result', 'obstacle', 'follow_up', 'photo_path', 'status', 'opened_by', 'closed_at', 'validated_by', 'validated_at'];

    protected function casts(): array
    {
        return ['date' => 'date', 'number' => 'integer', 'closed_at' => 'datetime', 'validated_at' => 'datetime'];
    }

    public function extracurricular(): BelongsTo
    {
        return $this->belongsTo(Extracurricular::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(ExtracurricularAttendance::class);
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
}
