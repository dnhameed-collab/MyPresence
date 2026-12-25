<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pendaftaran ekskul oleh siswa (maks. 3 per tahun ajaran) yang di-ACC guru pembina.
 * status: aktif (anggota) | menunggu (daftar, belum di-ACC) | ditolak. Anggota lama = aktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extracurricular_members', function (Blueprint $t) {
            $t->string('status', 10)->default('aktif')->after('academic_year');
            $t->timestamp('requested_at')->nullable()->after('status');
            $t->foreignId('decided_by')->nullable()->after('requested_at')->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable()->after('decided_by');
            $t->string('decision_note', 190)->nullable()->after('decided_at');
            $t->index(['school_id', 'academic_year', 'status'], 'ecm_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('extracurricular_members', function (Blueprint $t) {
            $t->dropIndex('ecm_status_idx');
            $t->dropConstrainedForeignId('decided_by');
            $t->dropColumn(['status', 'requested_at', 'decided_at', 'decision_note']);
        });
    }
};
