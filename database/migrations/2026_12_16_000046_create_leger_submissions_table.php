<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Integrasi Daftar Nilai → Leger Rapor (Skema B, 16 Des 2026): satu baris per buku nilai yang dikirim guru ke wali kelas.
 * status: sent (menunggu wali) · accepted (masuk leger, terkunci) · returned (dikembalikan wali / revisi disetujui) · revision (guru minta revisi).
 * scores = salinan Nilai Rapor saat dikirim {student_id: nilai}; leger hanya memakai baris accepted/revision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leger_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('grade_book_id')->constrained()->cascadeOnDelete();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->string('term', 24);
            $t->string('subject_column', 160);           // nama kolom mapel di master leger saat dikirim
            $t->string('status', 12);
            $t->json('scores')->nullable();
            $t->string('note', 500)->nullable();         // catatan wali saat mengembalikan
            $t->string('revision_reason', 500)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique('grade_book_id');
            $t->index(['school_id', 'classroom_id', 'term']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leger_submissions');
    }
};
