<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai ekskul dikirim koordinator ke rapor (tombol "Kirim ke rapor"):
 *  - extracurricular_members.grades_sent : nilai yang tampil di rapor, {"Gasal": {"g": "A", "at": "2026-12-22T08:00:00+07:00"}}.
 *    Kolom grades tetap menjadi draf koordinator.
 *  - extracurriculars.leger_name : nama kolom master leger pilihan koordinator (null = dicocokkan otomatis).
 * Predikat yang sudah diisi sebelum update dianggap sudah terkirim, supaya tidak ada nilai yang hilang dari rapor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extracurriculars', function (Blueprint $t) {
            $t->string('leger_name', 120)->nullable()->after('name');
        });
        Schema::table('extracurricular_members', function (Blueprint $t) {
            $t->json('grades_sent')->nullable()->after('grades');
        });

        DB::table('extracurricular_members')->whereNotNull('grades')->select(['id', 'grades', 'updated_at'])->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $r) {
                $sent = [];
                foreach ((array) json_decode((string) $r->grades, true) as $sem => $g) {
                    if ($g) {
                        $sent[$sem] = ['g' => $g, 'at' => \Carbon\CarbonImmutable::parse($r->updated_at ?? now())->toIso8601String()];
                    }
                }
                if ($sent) {
                    DB::table('extracurricular_members')->where('id', $r->id)->update(['grades_sent' => json_encode($sent)]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('extracurricular_members', function (Blueprint $t) {
            $t->dropColumn('grades_sent');
        });
        Schema::table('extracurriculars', function (Blueprint $t) {
            $t->dropColumn('leger_name');
        });
    }
};
