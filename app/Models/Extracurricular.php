<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Master ekstrakurikuler. Anggota, pertemuan & evaluasi dipisah per tahun ajaran. */
class Extracurricular extends Model
{
    use BelongsToSchool;

    public const CATEGORIES = ['Organisasi', 'Olahraga', 'Seni', 'Keagamaan', 'Akademik', 'Keterampilan', 'Teknologi', 'Lainnya'];

    public const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    protected $fillable = ['code', 'name', 'leger_name', 'category', 'day', 'starts_at', 'ends_at', 'location', 'quota', 'teacher_id', 'teacher_assigned_at', 'status', 'require_wifi', 'notes'];

    protected $hidden = ['qr_secret'];

    protected static function booted(): void
    {
        static::creating(function (self $e) {
            $e->qr_secret ??= Str::random(40);
            $e->code ??= self::nextCode();
        });
    }

    protected function casts(): array
    {
        return ['day' => 'integer', 'quota' => 'integer', 'teacher_assigned_at' => 'date', 'require_wifi' => 'boolean'];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(ExtracurricularMember::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ExtracurricularSession::class);
    }

    /** Kode berikutnya EKS-001, EKS-002, … (per sekolah). */
    public static function nextCode(): string
    {
        $n = static::query()->where('code', 'like', 'EKS-%')->pluck('code')->map(fn ($c) => (int) substr($c, 4))->max() ?? 0;

        return sprintf('EKS-%03d', $n + 1);
    }

    public function isActive(): bool
    {
        return $this->status === 'aktif';
    }

    public function scheduleText(): string
    {
        if (! $this->day) {
            return '-';
        }

        return self::DAYS[$this->day].($this->starts_at ? ', '.$this->starts_at.($this->ends_at ? '–'.$this->ends_at : '') : '');
    }
}
