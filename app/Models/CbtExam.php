<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ujian CBT. PTS/SAS dibuat admin; Ulangan Harian (uh) dibuat guru. Satu ujian = satu mapel; token berbeda di tiap kelas peserta. */
class CbtExam extends Model
{
    /** Sanksi keluar aplikasi saat ujian. */
    public const EXIT_ACTIONS = ['catat' => 'Hanya dicatat', 'kunci' => 'Ujian dikunci, dibuka pengawas', 'ulang' => 'Jawaban dihapus, ulang dari soal 1'];

    /** Jenis ujian: tab "PTS / SAS" (pts, pas, ujian) dan tab "Ulangan Harian" (uh). Kode 'pas' tetap di DB, labelnya SAS (format Daftar Nilai). */
    public const KINDS = ['pts' => 'PTS', 'pas' => 'SAS', 'ujian' => 'Ujian', 'uh' => 'Ulangan Harian'];

    use BelongsToSchool;

    protected $fillable = ['title', 'kind', 'teacher_id', 'grade_lm', 'subject', 'grade', 'code', 'starts_at', 'ends_at', 'duration_minutes', 'shuffle_questions', 'shuffle_options',
        'max_exits', 'exit_action', 'exit_allow', 'status', 'draft', 'published_at', 'created_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'published_at' => 'datetime', 'draft' => 'array',
            'shuffle_questions' => 'boolean', 'shuffle_options' => 'boolean', 'duration_minutes' => 'integer', 'max_exits' => 'integer', 'exit_allow' => 'integer', 'teacher_id' => 'integer', 'grade_lm' => 'integer'];
    }

    public function isUh(): bool
    {
        return $this->kind === 'uh';
    }

    /**
     * Kolom Daftar Nilai tujuan nilai akhir: UH → "lm{n-1}", PTS → "sts_tes"/"sts_nontes", SAS → "sas_tes"/"sas_nontes".
     * null = tidak disinkron (ujian lain, atau guru memilih "Tidak dimasukkan").
     */
    public function gradeColumn(?CbtExamClass $class = null): ?string
    {
        if ($this->isUh()) {
            $i = (int) $this->grade_lm;

            return $i >= 1 && $i <= GradeBook::MAX_LM ? 'lm'.($i - 1) : null;
        }
        if (! in_array($this->kind, ['pts', 'pas'], true)) {
            return null;
        }
        $t = $class ? $class->target() : 'tes';
        if ($t === 'off') {
            return null;
        }

        return ($this->kind === 'pts' ? 'sts' : 'sas').($t === 'praktik' ? '_nontes' : '_tes');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind ?: 'ujian'] ?? 'Ujian';
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(CbtExamQuestion::class)->orderBy('number');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(CbtExamClass::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CbtAttempt::class);
    }

    /** draf | terbit (belum mulai) | berlangsung | selesai */
    public function phase(): string
    {
        if ($this->status !== 'terbit') {
            return 'draf';
        }
        $now = now();

        return $now->lt($this->starts_at) ? 'terbit' : ($now->lt($this->ends_at) ? 'berlangsung' : 'selesai');
    }
}
