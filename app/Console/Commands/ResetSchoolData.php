<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\Platform\SchoolReset;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Reset pabrik data sekolah (selesai piloting). Tanpa --konfirmasi hanya menampilkan ringkasan (dry-run, aman).
 *   php artisan mypresence:reset-data smkcbmpwt                                    → ringkasan saja
 *   php artisan mypresence:reset-data smkcbmpwt --simpan=ekskul                    → ringkasan, daftar ekskul disimpan
 *   php artisan mypresence:reset-data smkcbmpwt --simpan=ekskul --konfirmasi=smkcbmpwt   → backup + hapus (masih ditanya y/n)
 * Pilihan --simpan (pisahkan koma): guru, kelas, siswa (otomatis + kelas), ekskul.
 */
class ResetSchoolData extends Command
{
    protected $signature = 'mypresence:reset-data {subdomain}
        {--simpan= : Kelompok data yang DIPERTAHANKAN, pisahkan koma: guru,kelas,siswa,ekskul}
        {--konfirmasi= : Ketik ulang subdomain untuk benar-benar menghapus}
        {--tanpa-backup-db : Lewati backup database penuh (backup sekolah tetap dibuat)}';

    protected $description = 'Kosongkan data operasional satu sekolah; pengaturan, paket, tagihan & akun admin tetap.';

    private const LABELS = [
        'users' => 'Akun guru & siswa', 'teachers' => 'Guru', 'students' => 'Siswa', 'student_profiles' => 'Biodata siswa',
        'student_enrollments' => 'Riwayat kelas siswa', 'classrooms' => 'Kelas', 'schedules' => 'Jadwal', 'user_devices' => 'HP terdaftar',
        'attendances' => 'Presensi siswa', 'teacher_attendances' => 'Kehadiran guru', 'teacher_class_entries' => 'Masuk kelas guru',
        'journals' => 'Jurnal', 'assignments' => 'Tugas', 'assignment_done' => 'Tugas dikumpulkan', 'assignment_files' => 'Berkas tugas',
        'announcements' => 'Informasi', 'agenda_pages' => 'Agenda', 'habit_submissions' => 'Pembiasaan',
        'library_items' => 'Koleksi MP-Library', 'library_activity' => 'Aktivitas MP-Library', 'library_access_logs' => 'Log akses MP-Library',
        'duty_rosters' => 'Jadwal piket', 'class_notes' => 'Catatan kelas', 'class_cash_entries' => 'Kas kelas', 'class_cash_settings' => 'Pengaturan kas kelas',
        'leger_distributions' => 'Distribusi leger', 'leger_entries' => 'Isian leger', 'grade_books' => 'Daftar nilai', 'grade_entries' => 'Isian nilai', 'leger_submissions' => 'Kiriman nilai ke leger',
        'cbt_banks' => 'Paket soal CBT', 'cbt_questions' => 'Soal CBT', 'cbt_exams' => 'Ujian CBT', 'cbt_exam_questions' => 'Soal ujian CBT',
        'cbt_exam_classes' => 'Kelas ujian CBT', 'cbt_attempts' => 'Pengerjaan CBT', 'cbt_answers' => 'Jawaban CBT', 'cbt_exam_logs' => 'Log ujian CBT',
        'data_imports' => 'Riwayat impor', 'data_exports' => 'Riwayat ekspor', 'legal_acceptances' => 'Persetujuan privasi', 'audit_logs' => 'Log aktivitas',
        'user_notifications' => 'Notifikasi', 'academic_year_closures' => 'Riwayat tutup tahun', 'semester_switches' => 'Riwayat pergantian semester', 'schedule_archives' => 'Arsip jadwal',
        'extracurriculars' => 'Daftar ekskul', 'extracurricular_members' => 'Anggota ekskul', 'extracurricular_sessions' => 'Pertemuan ekskul',
        'extracurricular_attendances' => 'Presensi ekskul', 'extracurricular_evaluations' => 'Evaluasi ekskul',
        'lesson_periods' => 'Jam pelajaran', 'school_rooms' => 'Ruang denah', 'invoices' => 'Tagihan langganan',
    ];

    public function handle(SchoolReset $reset): int
    {
        $school = School::query()->where('subdomain', $this->argument('subdomain'))->first();
        if (! $school) {
            $this->error('Sekolah tidak ditemukan. Cek subdomain di panel super-admin (kolom "Link portal").');

            return self::FAILURE;
        }
        try {
            $keep = SchoolReset::normalizeKeep(explode(',', (string) $this->option('simpan')));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $p = $reset->preview($school, $keep);
        $fmt = fn ($n) => number_format($n, 0, ',', '.');
        $this->info("Sekolah: {$school->name} ({$school->subdomain}, id {$school->id})");
        $this->table(['DIHAPUS', 'Tabel', 'Baris'], collect($p['rows'])->map(fn ($n, $t) => [self::LABELS[$t] ?? $t, $t, $fmt($n)])->values()->all());
        $this->line('Total dihapus: '.$fmt(array_sum($p['rows'])).' baris + '.$fmt($p['files']).' berkas unggahan.');
        $this->table(['DIPERTAHANKAN', 'Tabel', 'Baris'], collect($p['kept'])->map(fn ($n, $t) => [self::LABELS[$t] ?? $t, $t, $fmt($n)])->values()
            ->push(['Akun (admin'.(array_intersect(['guru', 'siswa'], $keep) ? ' + '.implode(', ', array_intersect(['guru', 'siswa'], $keep)) : '').')', 'users', $fmt($p['kept_users'])])->all());
        $this->line('Juga tetap: data sekolah, logo, paket & menu, tema, tahun ajaran & semester, master rapor/mapel, batas presensi, WiFi sekolah, denah ('.$p['kept_files'].' berkas).');
        if (! in_array('guru', $keep, true)) {
            $this->line('Koordinator bidang/pembiasaan dikosongkan (gurunya ikut terhapus).');
        }

        if ($this->option('konfirmasi') !== $school->subdomain) {
            $this->warn('DRY-RUN: belum ada yang dihapus. Untuk menjalankan tambahkan --konfirmasi='.$school->subdomain);

            return self::SUCCESS;
        }
        if ($this->input->isInteractive() && ! $this->confirm("Yakin menghapus data di atas dari {$school->name}? Backup dibuat dulu.", false)) {
            $this->warn('Dibatalkan. Tidak ada yang dihapus.');

            return self::SUCCESS;
        }

        $this->line('Membuat backup lalu menghapus…');
        $r = $reset->run($school, 'Terminal (reset data)', $keep, ! $this->option('tanpa-backup-db'));
        $this->info('Selesai: '.$fmt(array_sum($r['rows'])).' baris & '.$fmt($r['files']).' berkas dihapus.');
        $this->info('Backup sekolah: '.$r['backup'].' → pulihkan: php artisan school:restore '.$school->subdomain.' '.$r['backup']);
        if ($r['db_backup']) {
            $this->info('Backup database penuh: '.$r['db_backup'].' (unduh di panel → Operasional, isinya database.sql)');
        }

        return self::SUCCESS;
    }
}
