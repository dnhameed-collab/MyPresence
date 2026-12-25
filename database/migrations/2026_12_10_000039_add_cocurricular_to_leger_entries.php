<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master rapor per tingkat (X/XI/XII): leger kini juga menyimpan predikat kokurikuler dan catatan wali kelas per siswa.
 * Struktur master per tingkat disimpan di schools.settings.leger.grades (tanpa tabel baru).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leger_entries', function (Blueprint $t) {
            $t->string('co_curricular', 60)->nullable()->after('absences');
            $t->text('homeroom_note')->nullable()->after('co_curricular');
        });
    }

    public function down(): void
    {
        Schema::table('leger_entries', function (Blueprint $t) {
            $t->dropColumn(['co_curricular', 'homeroom_note']);
        });
    }
};
