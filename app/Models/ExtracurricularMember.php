<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Anggota ekskul pada satu tahun ajaran. role terisi = pengurus siswa (koordinator, wakil, …). */
class ExtracurricularMember extends Model
{
    use BelongsToSchool;

    public const ROLES = ['koordinator' => 'Koordinator', 'wakil' => 'Wakil', 'sekretaris' => 'Sekretaris', 'bendahara' => 'Bendahara'];

    public const GRADES = ['A', 'B', 'C', 'D'];

    /** Anggota resmi | daftar menunggu ACC pembina | ditolak pembina. */
    public const ACTIVE = 'aktif';

    public const PENDING = 'menunggu';

    public const REJECTED = 'ditolak';

    /** Batas ekskul yang boleh diikuti/didaftar satu siswa per tahun ajaran. */
    public const MAX_PER_STUDENT = 3;

    protected $fillable = ['extracurricular_id', 'student_id', 'academic_year', 'status', 'requested_at', 'decided_by', 'decided_at', 'decision_note', 'role', 'role_assigned_at', 'can_record', 'grades', 'grades_sent'];

    protected function casts(): array
    {
        return ['role_assigned_at' => 'date', 'can_record' => 'boolean', 'grades' => 'array', 'grades_sent' => 'array', 'requested_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /** Predikat yang sudah dikirim ke rapor pada semester itu (draf ada di grades). */
    public function sentGrade(string $semester): ?string
    {
        return ($this->grades_sent[$semester]['g'] ?? null) ?: null;
    }

    public function scopeActive($q)
    {
        return $q->where('status', self::ACTIVE);
    }

    public function extracurricular(): BelongsTo
    {
        return $this->belongsTo(Extracurricular::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
