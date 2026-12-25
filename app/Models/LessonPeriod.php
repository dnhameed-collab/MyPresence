<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Jam KBM: satu baris = satu jam pelajaran atau sesi non-pelajaran (is_break: Istirahat, Apel Pagi, Pembiasaan).
 * day NULL = jam umum semua hari; day 1–7 = jam khusus hari itu (mis. Jumat) yang menggantikan jam umum.
 */
class LessonPeriod extends Model
{
    use BelongsToSchool, HasFactory;

    protected $fillable = ['label', 'starts_at', 'ends_at', 'is_break', 'day', 'sort'];

    protected function casts(): array
    {
        return ['is_break' => 'boolean', 'day' => 'integer', 'sort' => 'integer'];
    }

    /** Hari yang punya jam KBM khusus, mis. [5] untuk Jumat. @return list<int> */
    public static function specialDays(): array
    {
        return static::query()->whereNotNull('day')->distinct()->orderBy('day')->pluck('day')->map(fn ($d) => (int) $d)->all();
    }

    /** Semua baris Jam KBM yang berlaku pada hari ISO $day (1 = Senin); null = jam umum. */
    public static function forDay(?int $day): Collection
    {
        if ($day && static::query()->where('day', $day)->exists()) {
            return static::query()->where('day', $day)->orderBy('sort')->get();
        }
        $common = static::query()->whereNull('day')->orderBy('sort')->get();
        if ($common->isNotEmpty()) {
            return $common;
        }
        // Hanya ada jam khusus (tanpa jam umum): pakai set khusus pertama sebagai cadangan.
        $first = static::query()->min('day');

        return $first ? static::query()->where('day', $first)->orderBy('sort')->get() : $common;
    }

    /** Hanya jam pelajaran (tanpa istirahat/apel) pada hari itu, urut jam ke-1, 2, … */
    public static function lessonsForDay(?int $day): Collection
    {
        return static::forDay($day)->where('is_break', false)->values();
    }
}
