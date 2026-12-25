<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pergantian semester Gasal → Genap (kalender semester diisi manual di Tahun Ajaran & Kelulusan).
 *  - semester_switches : riwayat pergantian + salinan pengaturan sebelum pergantian (untuk dibatalkan ≤ 7 hari).
 *  - schedule_archives.semester_switch_id : jadwal KBM yang diarsipkan saat pergantian semester.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('semester_switches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year', 9);
            $t->string('from_semester', 6);
            $t->string('to_semester', 6);
            $t->date('effective_date');
            $t->boolean('automatic')->default(false);
            $t->json('options')->nullable();
            $t->longText('snapshot')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('undone_at')->nullable();
            $t->timestamps();
            $t->index(['school_id', 'academic_year']);
        });

        Schema::table('schedule_archives', function (Blueprint $t) {
            $t->foreignId('semester_switch_id')->nullable()->after('academic_year_closure_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('schedule_archives', function (Blueprint $t) {
            $t->dropConstrainedForeignId('semester_switch_id');
        });
        Schema::dropIfExists('semester_switches');
    }
};
