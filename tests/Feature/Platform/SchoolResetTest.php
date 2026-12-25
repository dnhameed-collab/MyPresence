<?php

namespace Tests\Feature\Platform;

use App\Models\Announcement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Reset pabrik data sekolah: data & akun guru/siswa hilang, pengaturan + admin + sekolah lain utuh. */
class SchoolResetTest extends TestCase
{
    public function test_reset_data_sekolah(): void
    {
        Storage::fake('local');
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        $other = $this->makeSchool(['subdomain' => 'smkn2']);
        $school = $s['school'];
        $school->update(['settings' => array_merge((array) $school->settings, ['info_coordinators' => ['sarpras' => $s['teacher']->id], 'academic_year' => '2026/2027'])]);
        $this->tenant()->run($school, fn () => Announcement::create(['title' => 'X', 'body' => 'Y', 'audience' => 'semua', 'category' => 'umum', 'created_by' => $s['admin']->id]));
        $this->tenant()->forget();
        Storage::disk('local')->put('school_'.$school->id.'/tugas/a.pdf', 'x');

        // Tanpa --konfirmasi: hanya ringkasan.
        $this->artisan('mypresence:reset-data', ['subdomain' => 'smkn1'])->assertSuccessful();
        $this->assertSame(1, DB::table('students')->where('school_id', $school->id)->count());

        $this->artisan('mypresence:reset-data', ['subdomain' => 'smkn1', '--konfirmasi' => 'smkn1', '--tanpa-backup-db' => true])
            ->expectsConfirmation('Yakin menghapus data di atas dari '.$school->name.'? Backup dibuat dulu.', 'yes')->assertSuccessful();
        foreach (['teachers', 'students', 'classrooms', 'announcements', 'attendances'] as $t) {
            $this->assertSame(0, DB::table($t)->where('school_id', $school->id)->count(), $t);
        }
        $this->assertSame(['admin'], DB::table('users')->where('school_id', $school->id)->pluck('role')->unique()->values()->all());
        $fresh = $school->fresh();
        $this->assertSame('2026/2027', $fresh->settings['academic_year']);
        $this->assertArrayNotHasKey('info_coordinators', $fresh->settings);
        $this->assertFalse(Storage::disk('local')->exists('school_'.$school->id.'/tugas/a.pdf'));
        $this->assertNotEmpty(Storage::disk(config('tenancy.backup_disk', 'local'))->files('backups/school_'.$school->id));

        // Sekolah lain tidak tersentuh.
        $this->assertSame(1, DB::table('students')->where('school_id', $other['school']->id)->count());
        $this->assertSame(1, DB::table('teachers')->where('school_id', $other['school']->id)->count());
    }

    /** --simpan=ekskul: daftar ekskul tetap (tanpa pembina), anggota ikut hilang; ruang denah lepas dari kelas; batal = tidak ada yang hilang. */
    public function test_reset_simpan_ekskul_dan_batal(): void
    {
        Storage::fake('local');
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        $school = $s['school'];
        $ekskul = DB::table('extracurriculars')->insertGetId(['school_id' => $school->id, 'code' => 'PMR', 'name' => 'PMR', 'teacher_id' => $s['teacher']->id,
            'teacher_assigned_at' => now()->toDateString(), 'status' => 'aktif', 'require_wifi' => false, 'qr_secret' => 'abcdefgh', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('extracurricular_members')->insert(['school_id' => $school->id, 'extracurricular_id' => $ekskul, 'student_id' => $s['student']->id,
            'academic_year' => '2026/2027', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_rooms')->insert(['school_id' => $school->id, 'classroom_id' => $s['classroom']->id, 'building' => 'A', 'floor' => 1, 'name' => 'R1', 'created_at' => now(), 'updated_at' => now()]);

        // Dijawab "tidak" → tidak ada yang dihapus.
        $this->artisan('mypresence:reset-data', ['subdomain' => 'smkn1', '--simpan' => 'ekskul', '--konfirmasi' => 'smkn1', '--tanpa-backup-db' => true])
            ->expectsConfirmation('Yakin menghapus data di atas dari '.$school->name.'? Backup dibuat dulu.', 'no')->assertSuccessful();
        $this->assertSame(1, DB::table('students')->where('school_id', $school->id)->count());

        $this->artisan('mypresence:reset-data', ['subdomain' => 'smkn1', '--simpan' => 'ekskul', '--konfirmasi' => 'smkn1', '--tanpa-backup-db' => true, '--no-interaction' => true])->assertSuccessful();
        $e = DB::table('extracurriculars')->where('id', $ekskul)->first();
        $this->assertNotNull($e);
        $this->assertNull($e->teacher_id);
        $this->assertSame(0, DB::table('extracurricular_members')->where('school_id', $school->id)->count());
        $this->assertSame(0, DB::table('teachers')->where('school_id', $school->id)->count());
        $this->assertSame(2, DB::table('lesson_periods')->where('school_id', $school->id)->count());
        $room = DB::table('school_rooms')->where('school_id', $school->id)->first();
        $this->assertNotNull($room);
        $this->assertNull($room->classroom_id);
    }

    public function test_pilihan_simpan_tidak_dikenal_ditolak(): void
    {
        $this->makeSchool(['subdomain' => 'smkn1']);
        $this->artisan('mypresence:reset-data', ['subdomain' => 'smkn1', '--simpan' => 'mapel'])->assertFailed();
    }
}
