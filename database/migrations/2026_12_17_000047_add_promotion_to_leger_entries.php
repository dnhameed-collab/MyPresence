<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keputusan naik/tinggal kelas per siswa untuk rapor semester genap (null = naik). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leger_entries', function (Blueprint $t) {
            $t->string('promotion', 10)->nullable()->after('homeroom_note');
        });
    }

    public function down(): void
    {
        Schema::table('leger_entries', function (Blueprint $t) {
            $t->dropColumn('promotion');
        });
    }
};
