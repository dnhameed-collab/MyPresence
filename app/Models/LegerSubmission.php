<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pengiriman Nilai Rapor satu buku Daftar Nilai ke Leger Rapor wali kelas (lihat App\Services\Grades\LegerIntegration). */
class LegerSubmission extends Model
{
    use BelongsToSchool;

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const RETURNED = 'returned';

    public const REVISION = 'revision';

    /** Status yang nilainya dipakai leger (revisi diminta tetapi belum disetujui = nilai lama tetap berlaku). */
    public const IN_LEGER = [self::ACCEPTED, self::REVISION];

    protected $fillable = ['grade_book_id', 'classroom_id', 'term', 'subject_column', 'status', 'scores', 'note', 'revision_reason', 'sent_at', 'sent_by', 'reviewed_at', 'reviewed_by'];

    protected function casts(): array
    {
        return ['scores' => 'array', 'sent_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(GradeBook::class, 'grade_book_id');
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }
}
