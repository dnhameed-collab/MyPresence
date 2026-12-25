<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai PTS/SAS CBT → Daftar Nilai: guru pengampu (pemilik buku nilai) memilih kolom tujuan per kelas.
 * null/tes = kolom Tes (bawaan), praktik = kolom Praktik, off = tidak dimasukkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cbt_exam_classes', function (Blueprint $t) {
            $t->string('grade_target', 10)->nullable()->after('essay_grader_id');
        });
    }

    public function down(): void
    {
        Schema::table('cbt_exam_classes', function (Blueprint $t) {
            $t->dropColumn('grade_target');
        });
    }
};
