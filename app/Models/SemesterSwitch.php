<?php

namespace App\Models;

use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riwayat pergantian semester (Gasal → Genap) + salinan pengaturan sebelumnya untuk dibatalkan. */
class SemesterSwitch extends Model
{
    use BelongsToSchool;

    public const UNDO_DAYS = 7;

    protected $fillable = ['academic_year', 'from_semester', 'to_semester', 'effective_date', 'automatic', 'options', 'snapshot', 'created_by', 'undone_at'];

    protected $hidden = ['snapshot'];

    protected function casts(): array
    {
        return ['options' => 'array', 'snapshot' => 'array', 'automatic' => 'boolean', 'effective_date' => 'date', 'undone_at' => 'datetime'];
    }

    public function canUndo(): bool
    {
        return ! $this->undone_at && $this->created_at->gt(now()->subDays(self::UNDO_DAYS));
    }

    public function undoUntil(): \Illuminate\Support\Carbon
    {
        return $this->created_at->copy()->addDays(self::UNDO_DAYS);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
