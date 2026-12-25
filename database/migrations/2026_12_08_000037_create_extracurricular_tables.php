<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ekstrakurikuler (menu "Ekskul"):
 *  - extracurriculars             : master ekskul (tetap lintas tahun) + guru koordinator + rahasia QR statis.
 *  - extracurricular_members      : anggota per tahun ajaran; pengurus siswa = kolom role pada anggota.
 *  - extracurricular_sessions     : pertemuan = jurnal kegiatan (+ status dibuka/selesai/tervalidasi).
 *  - extracurricular_attendances  : presensi H/I/S/A per siswa per pertemuan (scan QR atau manual).
 *  - extracurricular_evaluations  : evaluasi per semester.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extracurriculars', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 80);
            $t->string('category', 40)->nullable();
            $t->unsignedTinyInteger('day')->nullable();          // 1 = Senin … 7 = Minggu (ISO)
            $t->string('starts_at', 5)->nullable();              // "14:00"
            $t->string('ends_at', 5)->nullable();
            $t->string('location', 120)->nullable();
            $t->unsignedSmallInteger('quota')->nullable();
            $t->foreignId('teacher_id')->nullable()->constrained()->nullOnDelete(); // guru koordinator / pembina
            $t->date('teacher_assigned_at')->nullable();
            $t->string('status', 10)->default('aktif');          // aktif | nonaktif
            $t->boolean('require_wifi')->default(false);         // scan QR wajib dari WiFi sekolah
            $t->string('notes', 500)->nullable();
            $t->string('qr_secret', 40);
            $t->timestamps();
            $t->unique(['school_id', 'code']);
        });

        Schema::create('extracurricular_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('extracurricular_id')->constrained()->cascadeOnDelete();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year', 9);
            $t->string('role', 20)->nullable();                  // koordinator | wakil | sekretaris | bendahara
            $t->date('role_assigned_at')->nullable();
            $t->boolean('can_record')->default(false);           // pengurus boleh membuka pertemuan & mencatat presensi
            $t->json('grades')->nullable();                      // {"Gasal":"A","Genap":"B"} → Leger rapor
            $t->timestamps();
            $t->unique(['extracurricular_id', 'student_id', 'academic_year'], 'ecm_unique');
            $t->index(['school_id', 'student_id', 'academic_year']);
        });

        Schema::create('extracurricular_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('extracurricular_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year', 9);
            $t->string('semester', 5);
            $t->date('date');
            $t->unsignedSmallInteger('number');                  // pertemuan ke-
            $t->string('starts_at', 5)->nullable();
            $t->string('ends_at', 5)->nullable();
            $t->string('place', 120)->nullable();
            $t->string('topic', 190)->nullable();
            $t->text('objective')->nullable();
            $t->string('method', 190)->nullable();
            $t->text('activity')->nullable();
            $t->text('result')->nullable();
            $t->text('obstacle')->nullable();
            $t->text('follow_up')->nullable();
            $t->string('photo_path')->nullable();
            $t->string('status', 12)->default('dibuka');         // dibuka | selesai | tervalidasi
            $t->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('validated_at')->nullable();
            $t->timestamps();
            $t->unique(['extracurricular_id', 'date'], 'ecs_day_unique');
            $t->index(['school_id', 'academic_year', 'semester']);
        });

        Schema::create('extracurricular_attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('extracurricular_session_id')->constrained()->cascadeOnDelete();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->char('status', 1);                               // H | I | S | A
            $t->string('method', 6)->default('manual');          // qr | manual | auto (alpa otomatis saat ditutup)
            $t->timestamp('checked_in_at')->nullable();
            $t->string('note', 190)->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('recorded_name', 120)->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamps();
            $t->unique(['extracurricular_session_id', 'student_id'], 'eca_unique');
        });

        Schema::create('extracurricular_evaluations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('extracurricular_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year', 9);
            $t->string('semester', 5);
            $t->text('target')->nullable();
            $t->text('achievement')->nullable();
            $t->text('participation')->nullable();
            $t->text('accomplishment')->nullable();              // prestasi / produk
            $t->text('obstacle')->nullable();
            $t->text('recommendation')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['extracurricular_id', 'academic_year', 'semester'], 'ece_term_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extracurricular_evaluations');
        Schema::dropIfExists('extracurricular_attendances');
        Schema::dropIfExists('extracurricular_sessions');
        Schema::dropIfExists('extracurricular_members');
        Schema::dropIfExists('extracurriculars');
    }
};
