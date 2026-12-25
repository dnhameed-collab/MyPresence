<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kelas peserta ujian: token kelas (terenkripsi, untuk kartu token) + guru penilai essay.
 * Guru penilai essay = pemilik buku nilai untuk PTS/SAS; grade_target = kolom tujuan pilihan guru (tes|praktik|off).
 */
class CbtExamClass extends Model
{
    use BelongsToSchool;

    public $timestamps = false;

    protected $fillable = ['cbt_exam_id', 'classroom_id', 'essay_grader_id', 'grade_target', 'token', 'token_at'];

    /** Pilihan kolom nilai PTS/SAS di Daftar Nilai. */
    public const TARGETS = ['tes' => 'Tes', 'praktik' => 'Praktik', 'off' => 'Tidak dimasukkan'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'token_at' => 'datetime'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CbtExam::class, 'cbt_exam_id');
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'essay_grader_id');
    }

    /**
     * Token kelas. Dengan awalan: "X2-K7QP" (tingkat X, rombel ke-2 di ujian ini) + 4 karakter acak.
     * Tanpa awalan: 6 karakter acak. Tanpa huruf/angka yang mirip (O/0, I/1).
     */
    public static function newToken(?string $prefix = null): string
    {
        $c = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $rand = fn (int $n) => implode('', array_map(fn () => $c[random_int(0, strlen($c) - 1)], range(1, $n)));

        return $prefix ? $prefix.'-'.$rand(4) : $rand(6);
    }

    /** Bentuk pembanding token: huruf besar, tanpa spasi/tanda minus ("x2 - k7qp" = "X2K7QP"). */
    public static function normalize(?string $token): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $token));
    }

    /** Kolom tujuan PTS/SAS: "tes" (bawaan), "praktik", atau "off". */
    public function target(): string
    {
        return array_key_exists((string) $this->grade_target, self::TARGETS) ? $this->grade_target : 'tes';
    }
}
