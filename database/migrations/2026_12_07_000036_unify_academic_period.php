<?php

use App\Support\SchoolLevel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pergantian tahun ajaran yang lengkap:
 *  - schools.settings.semester  : satu sumber periode (Gasal/Genap) untuk Leger, Daftar Nilai, CBT. Disalin dari settings.leger.semester.
 *  - class_cash_entries.academic_year : buku kas per tahun ajaran (saldo lama diarsipkan atau dipindah saat Tutup Tahun Ajaran).
 *  - schedule_archives          : salinan jadwal KBM tahun lalu bila jadwal dikosongkan saat Tutup Tahun Ajaran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_cash_entries', function (Blueprint $t) {
            $t->string('academic_year', 9)->nullable()->after('classroom_id');
            $t->index(['school_id', 'classroom_id', 'academic_year'], 'cce_year_idx');
        });

        Schema::create('schedule_archives', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year', 9);
            $t->foreignId('academic_year_closure_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('count')->default(0);
            $t->longText('rows');                    // JSON: baris schedules + nama kelas & guru saat itu
            $t->timestamps();
            $t->index(['school_id', 'academic_year']);
        });

        foreach (DB::table('schools')->get(['id', 'settings', 'timezone']) as $school) {
            $settings = json_decode((string) $school->settings, true) ?: [];
            $start = SchoolLevel::validYearStart((string) ($settings['year_start'] ?? '')) ? $settings['year_start'] : '07-01';
            $current = preg_match('/^\d{4}\/\d{4}$/', (string) ($settings['academic_year'] ?? '')) ? $settings['academic_year'] : null;

            if (! isset($settings['semester']) && in_array($settings['leger']['semester'] ?? null, ['Gasal', 'Genap'], true)) {
                $settings['semester'] = $settings['leger']['semester'];
                DB::table('schools')->where('id', $school->id)->update(['settings' => json_encode($settings)]);
            }

            // Kas lama (MyPresence baru dipakai sejak Nov 2026, belum pernah ada Tutup Tahun): semua masuk tahun ajaran berjalan.
            $year = $current ?? SchoolLevel::academicYear(new DateTimeImmutable('now', new DateTimeZone((string) ($school->timezone ?: 'Asia/Jakarta'))), $start);
            DB::table('class_cash_entries')->where('school_id', $school->id)->whereNull('academic_year')->update(['academic_year' => $year]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_archives');
        Schema::table('class_cash_entries', function (Blueprint $t) {
            $t->dropIndex('cce_year_idx');
            $t->dropColumn('academic_year');
        });
    }
};
