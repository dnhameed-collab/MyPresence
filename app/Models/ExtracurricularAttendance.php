<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Presensi satu siswa pada satu pertemuan ekskul: H (hadir) | I (izin) | S (sakit) | A (alpa). */
class ExtracurricularAttendance extends Model
{
    use BelongsToSchool;

    public const STATUSES = ['H' => 'Hadir', 'I' => 'Izin', 'S' => 'Sakit', 'A' => 'Alpa'];

    protected $fillable = ['extracurricular_session_id', 'student_id', 'status', 'method', 'checked_in_at', 'note', 'recorded_by', 'recorded_name', 'ip'];

    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(ExtracurricularSession::class, 'extracurricular_session_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
