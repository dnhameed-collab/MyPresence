<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AcademicYearClosure;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\SchoolLevel;
use Tests\TestCase;

/** Tahap 6: tutup tahun ajaran, kelulusan → alumni hanya-baca, mutasi/keluar, surat keterangan, anonimisasi. */
class LifecycleTest extends TestCase
{
    private array $s;

    private Classroom $xi;

    private Classroom $xii;

    private Student $senior;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkn1', 'level' => 'sma']);
        $this->tenant()->run($this->s['school'], function () {
            $this->xi = Classroom::create(['name' => 'XI-FKK 1']);
            $this->xii = Classroom::create(['name' => 'XII-FKK 1']);
            $u = User::factory()->create(['role' => Role::Student, 'username' => '3001', 'password' => 'rahasia123']);
            $this->senior = Student::create(['user_id' => $u->id, 'nis' => '3001', 'name' => 'Bima', 'classroom_id' => $this->xii->id]);
        });
    }

    public function test_penanda_rombel_dan_tingkat_berikutnya(): void
    {
        $this->assertSame('A', SchoolLevel::suffixOf('7A'));
        $this->assertSame('B', SchoolLevel::suffixOf('VIII-B'));
        $this->assertSame('FKK1', SchoolLevel::suffixOf('XI-FKK 1'));
        $this->assertSame('8', SchoolLevel::nextGrade('7', 'smp'));
        $this->assertNull(SchoolLevel::nextGrade('XII', 'sma'));
    }

    public function test_tutup_tahun_ajaran_naik_kelas_dan_lulus_lalu_batalkan(): void
    {
        $school = $this->s['school'];
        $from = $this->tenant()->run($school, fn () => $school->fresh()->currentAcademicYear());

        $this->actingAs($this->s['admin'])->get($this->at($school, 'tahun-ajaran?tab=tutup'))->assertOk()->assertSee('Naik ke XI-FKK 1');

        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/tutup'), [
            'mapping' => [$this->s['classroom']->id => (string) $this->xi->id, $this->xi->id => (string) $this->xii->id, $this->xii->id => 'lulus'],
            'confirm' => 'salah',
        ])->assertSessionHasErrors('confirm');

        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/tutup'), [
            'mapping' => [$this->s['classroom']->id => (string) $this->xi->id, $this->xi->id => (string) $this->xii->id, $this->xii->id => 'lulus'],
            'confirm' => 'TUTUP',
        ])->assertRedirect();

        $this->tenant()->run($school, function () use ($school, $from) {
            $to = \App\Services\Lifecycle\YearClosure::nextYear($from);
            $this->assertSame($to, $school->fresh()->currentAcademicYear());
            $this->assertSame($this->xi->id, $this->s['student']->fresh()->classroom_id);
            $senior = $this->senior->fresh();
            $this->assertSame('lulus', $senior->status);
            $this->assertFalse($senior->is_active);
            $this->assertTrue($senior->user->is_active); // alumni hanya-baca 90 hari
            $this->assertSame('naik', StudentEnrollment::where('student_id', $this->s['student']->id)->where('academic_year', $from)->value('status'));
            $this->assertSame('XI-FKK 1', StudentEnrollment::where('student_id', $this->s['student']->id)->where('academic_year', $to)->value('classroom_name'));
            $this->assertSame('lulus', StudentEnrollment::where('student_id', $this->senior->id)->where('academic_year', $from)->value('status'));
        });

        // Tidak bisa ditutup dua kali
        $this->actingAs($this->s['admin'])->get($this->at($school, 'tahun-ajaran?tab=tutup'))->assertSee('sudah ditutup');

        $closure = $this->tenant()->run($school, fn () => AcademicYearClosure::first());
        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/'.$closure->id.'/batal'), ['confirm' => 'TUTUP'])->assertRedirect();

        $this->tenant()->run($school, function () use ($school, $from) {
            $this->assertSame($from, $school->fresh()->currentAcademicYear());
            $this->assertSame($this->s['classroom']->id, $this->s['student']->fresh()->classroom_id);
            $this->assertSame('aktif', $this->senior->fresh()->status);
            $this->assertSame(0, StudentEnrollment::where('academic_year', \App\Services\Lifecycle\YearClosure::nextYear($from))->count());
        });
    }

    public function test_tinggal_kelas_tetap_di_kelasnya(): void
    {
        $school = $this->s['school'];
        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/tutup'), [
            'mapping' => [$this->s['classroom']->id => (string) $this->xi->id, $this->xi->id => (string) $this->xii->id, $this->xii->id => 'lulus'],
            'repeaters' => [$this->senior->id], 'confirm' => 'TUTUP',
        ])->assertRedirect();

        $this->tenant()->run($school, function () {
            $s = $this->senior->fresh();
            $this->assertSame('aktif', $s->status);
            $this->assertSame($this->xii->id, $s->classroom_id);
            $this->assertEquals(['naik' => 1, 'tinggal' => 1, 'lulus' => 0, 'tetap' => 0], array_intersect_key(AcademicYearClosure::first()->summary, array_flip(['naik', 'tinggal', 'lulus', 'tetap'])));
        });
    }

    public function test_tutup_tahun_dengan_opsi_pengurus_wali_kas_jadwal_lalu_batalkan(): void
    {
        $school = $this->s['school'];
        $t = $this->s['teacher'];
        [$from, $sched] = $this->tenant()->run($school, function () use ($school, $t) {
            $this->s['classroom']->forceFill(['homeroom_teacher_id' => $t->id])->save();
            $this->s['student']->forceFill(['class_role' => 'bendahara_1'])->saveQuietly();
            \App\Models\ClassCashEntry::create(['classroom_id' => $this->s['classroom']->id, 'type' => 'masuk', 'category' => 'iuran', 'amount' => 50000,
                'date' => now()->toDateString(), 'recorded_name' => 'x']);
            \App\Models\ClassCashEntry::create(['classroom_id' => $this->xii->id, 'type' => 'masuk', 'category' => 'sumbangan', 'amount' => 7000,
                'date' => now()->toDateString(), 'recorded_name' => 'x']);
            $sc = \App\Models\Schedule::create(['classroom_id' => $this->s['classroom']->id, 'teacher_id' => $t->id, 'subject' => 'Matematika', 'day' => 1, 'period_start' => 1, 'period_count' => 2]);
            $school->forceFill(['settings' => array_replace($school->settings ?? [], ['semester' => 'Genap'])])->save();

            return [$school->fresh()->currentAcademicYear(), $sc];
        });
        $to = \App\Services\Lifecycle\YearClosure::nextYear($from);

        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/tutup'), [
            'mapping' => [$this->s['classroom']->id => (string) $this->xi->id, $this->xi->id => (string) $this->xii->id, $this->xii->id => 'lulus'],
            'options' => ['roles' => 'reset', 'homeroom' => 'ikut', 'schedules' => 'arsip', 'cash' => 'bawa'],
            'confirm' => 'TUTUP',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant()->run($school, function () use ($school, $t, $to, $from) {
            $this->assertSame('Gasal '.$to, $school->fresh()->currentTerm());
            $this->assertNull($this->s['student']->fresh()->class_role);
            $this->assertSame($t->id, $this->xi->fresh()->homeroom_teacher_id);      // wali ikut naik
            $this->assertNull($this->s['classroom']->fresh()->homeroom_teacher_id);   // tingkat awal kosong
            $this->assertSame(0, \App\Models\Schedule::count());
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('schedule_archives')->count());
            $carry = \App\Models\ClassCashEntry::where('academic_year', $to)->get();
            $this->assertCount(1, $carry);                                             // kelas lulus (XII) tidak dipindah
            $this->assertSame($this->xi->id, $carry[0]->classroom_id);
            $this->assertSame(50000, $carry[0]->amount);
            $this->assertSame(2, \App\Models\ClassCashEntry::where('academic_year', $from)->count());
        });

        // Kas yang dilihat bendahara: hanya tahun berjalan (saldo pindahan).
        $this->actingAs($this->s['admin'])->getJson($this->at($school, 'api/class-cash?classroom_id='.$this->xi->id))->assertOk()->assertJsonPath('balance', 50000);

        $this->actingAs($this->s['admin'])->get($this->at($school, 'tahun-ajaran/arsip/'.str_replace('/', '-', $from)))->assertOk()
            ->assertSee('X-FKK 1')->assertSee('Rp50.000')->assertSee('1 baris jadwal diarsipkan');
        $this->actingAs($this->s['admin'])->get($this->at($school, 'tahun-ajaran/arsip/'.str_replace('/', '-', $from).'/jadwal.csv'))->assertOk();

        $closure = $this->tenant()->run($school, fn () => AcademicYearClosure::first());
        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/'.$closure->id.'/batal'), ['confirm' => 'TUTUP'])->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant()->run($school, function () use ($school, $t, $from, $to) {
            $this->assertSame('Genap '.$from, $school->fresh()->currentTerm());
            $this->assertSame('bendahara_1', $this->s['student']->fresh()->class_role);
            $this->assertSame($t->id, $this->s['classroom']->fresh()->homeroom_teacher_id);
            $this->assertNull($this->xi->fresh()->homeroom_teacher_id);
            $this->assertSame(1, \App\Models\Schedule::count());
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table('schedule_archives')->count());
            $this->assertSame(0, \App\Models\ClassCashEntry::where('academic_year', $to)->count());
        });
    }

    public function test_satu_periode_untuk_leger_dan_daftar_nilai(): void
    {
        $school = $this->s['school'];
        $year = $this->tenant()->run($school, fn () => $school->fresh()->currentAcademicYear());

        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/periode'), ['semester' => 'Genap'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Genap '.$year, $school->fresh()->currentTerm());
        $this->actingAs($this->s['admin'])->getJson($this->at($school, 'api/leger'))->assertOk()
            ->assertJsonPath('term', 'Genap '.$year)->assertJsonPath('settings.year', $year);

        // Leger hanya mengganti semester; tahun ajaran lewat Tutup Tahun Ajaran.
        $this->actingAs($this->s['admin'])->putJson($this->at($school, 'api/leger/settings'), ['semester' => 'Gasal', 'year' => '2001/2002'])->assertStatus(422);
        $this->actingAs($this->s['admin'])->putJson($this->at($school, 'api/leger/settings'), ['semester' => 'Gasal', 'year' => $year])->assertOk();
        $this->assertSame('Gasal '.$year, $school->fresh()->currentTerm());

        // Awal tahun ajaran & koreksi tahun (sebelum pernah ditutup).
        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/periode'), ['year_start_month' => 7, 'year_start_day' => 15, 'academic_year' => '2030/2031'])->assertSessionHasNoErrors();
        $this->assertSame(['2030-07-15', '2031-07-14'], $school->fresh()->academicYearRange('2030/2031'));
        $this->assertSame('2030/2031', $school->fresh()->currentAcademicYear());
        $this->actingAs($this->s['admin'])->post($this->at($school, 'tahun-ajaran/periode'), ['academic_year' => '2030/2032'])->assertSessionHasErrors('academic_year');
    }

    public function test_alumni_hanya_bisa_melihat(): void
    {
        $this->tenant()->run($this->s['school'], fn () => $this->senior->forceFill(['status' => 'lulus', 'is_active' => false, 'left_at' => now()->toDateString(), 'classroom_id' => null])->saveQuietly());
        $u = $this->tenant()->run($this->s['school'], fn () => $this->senior->user);

        $this->actingAs($u)->getJson($this->at($this->s['school'], 'api/me'))->assertOk()
            ->assertJsonPath('user.student.status', 'lulus')->assertJsonPath('user.student.alumni_until', now()->addDays(90)->toDateString());
        $this->actingAs($u)->getJson($this->at($this->s['school'], 'api/attendance/mine'))->assertOk();
        $this->actingAs($u)->postJson($this->at($this->s['school'], 'api/attendance/scan'), ['token' => 'x'])->assertStatus(403)->assertJsonPath('alumni', true);
        $this->actingAs($u)->postJson($this->at($this->s['school'], 'api/notifications/read'), [])->assertOk();
    }

    public function test_mutasi_keluar_mematikan_akun_dan_bisa_diaktifkan_lagi(): void
    {
        $school = $this->s['school'];
        $this->actingAs($this->s['admin'])->post($this->at($school, 'data-siswa/'.$this->s['student']->id.'/keluar'), [
            'type' => 'mutasi_keluar', 'date' => now()->toDateString(), 'reason' => 'Pindah ke SMKN 2',
        ])->assertRedirect();

        $this->tenant()->run($school, function () {
            $st = $this->s['student']->fresh();
            $this->assertSame('mutasi_keluar', $st->status);
            $this->assertFalse($st->user->is_active);
            $this->assertSame(0, \App\Models\UserDevice::query()->where('user_id', $st->user_id)->whereNull('revoked_at')->count());
        });
        $this->postJson($this->at($school, 'api/auth/login'), ['username' => '1001', 'password' => '2009-05-12'])->assertStatus(422);

        $this->actingAs($this->s['admin'])->get($this->at($school, 'data-siswa?status=mutasi_keluar'))->assertOk()->assertSee('Aulia Rahma');
        $this->actingAs($this->s['admin'])->get($this->at($school, 'data-siswa/'.$this->s['student']->id.'/surat'))->assertOk()
            ->assertSee('SURAT KETERANGAN KEHADIRAN')->assertSee('Mutasi keluar');

        $this->actingAs($this->s['admin'])->post($this->at($school, 'data-siswa/'.$this->s['student']->id.'/aktifkan'), ['classroom_id' => $this->s['classroom']->id])->assertRedirect();
        $this->tenant()->run($school, fn () => $this->assertTrue($this->s['student']->fresh()->user->is_active));
    }

    public function test_guru_pensiun_mengosongkan_wali_kelas(): void
    {
        $school = $this->s['school'];
        $this->tenant()->run($school, fn () => $this->s['classroom']->forceFill(['homeroom_teacher_id' => $this->s['teacher']->id])->save());

        $this->actingAs($this->s['admin'])->post($this->at($school, 'data-guru/'.$this->s['teacher']->id.'/keluar'), [
            'type' => 'pensiun', 'date' => now()->toDateString(),
        ])->assertRedirect();

        $this->tenant()->run($school, function () {
            $this->assertNull($this->s['classroom']->fresh()->homeroom_teacher_id);
            $this->assertSame('pensiun', $this->s['teacher']->fresh()->status);
            $this->assertSame(1, \App\Models\UserNotification::where('user_id', $this->s['admin']->id)->where('type', 'homeroom_vacant')->count());
        });
    }

    public function test_anonimisasi_setelah_masa_simpan(): void
    {
        $school = $this->s['school'];
        $this->tenant()->run($school, fn () => $this->senior->forceFill(['status' => 'lulus', 'is_active' => false, 'left_at' => now()->subDays(400)->toDateString(), 'classroom_id' => null])->saveQuietly());

        $this->artisan('lifecycle:daily', ['--school' => 'smkn1'])->assertSuccessful();

        $this->tenant()->run($school, function () {
            $s = $this->senior->fresh();
            $this->assertSame('arsip', $s->status);
            $this->assertSame('Alumni #'.$s->id, $s->name);
            $this->assertSame('X'.$s->id, $s->nis);
            $this->assertFalse($s->user->is_active);
            $this->assertNull($s->user->email);
        });
    }
}
