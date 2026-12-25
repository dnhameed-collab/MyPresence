<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jam KBM khusus hari tertentu (mis. Jumat lebih pendek). day NULL = jam KBM umum (semua hari);
 * day 1–7 = hanya hari itu dan menggantikan jam umum pada hari tersebut.
 * Baris non-pelajaran (Apel Pagi, Pembiasaan, Istirahat) tetap is_break = true dengan label aslinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lesson_periods', function (Blueprint $t) {
            $t->unsignedTinyInteger('day')->nullable()->after('is_break');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_periods', function (Blueprint $t) {
            $t->dropColumn('day');
        });
    }
};
