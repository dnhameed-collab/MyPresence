<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Student;
use App\Services\ClassQrCode;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Hari libur (settings.holidays): scan ditutup, alpa otomatis & rekap melewati tanggal libur. */
class HolidayTest extends TestCase
{
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkn1']);
    }

    private function at_(string $localTime): void
    {
        $this->travelTo(CarbonImmutable::parse($localTime, 'Asia/Jakarta'));
    }

    private function scan()
    {
        $code = app(ClassQrCode::class)->current($this->s['classroom'])['payload'];

        return $this->actingAs($this->s['student']->user)->fromDevice($this->s['deviceToken'])->postJson($this->at($this->s['school'], 'api/attendance/scan'), ['code' => $code]);
    }

    private function addHoliday(array $body)
    {
        return $this->actingAs($this->s['admin'])->postJson($this->at($this->s['school'], 'api/holidays'), $body + ['kind' => 'semester']);
    }

    private function rows(): int
    {
        return Attendance::query()->withoutGlobalScopes()->count();
    }

    public function test_libur_semester_menutup_scan_dan_alpa_otomatis(): void
    {
        $this->at_('2026-12-18 10:00');
        $this->addHoliday(['name' => 'Libur Semester Gasal', 'start' => '2026-12-21', 'end' => '2027-01-02'])->assertCreated();

        $this->at_('2026-12-22 07:40'); // Selasa, dalam libur
        $this->scan()->assertStatus(422)->assertJsonPath('errors.code.0', 'Hari ini libur: Libur Semester Gasal. Scan QR ditutup.');
        $this->at_('2026-12-22 10:00');
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(0, $this->rows());

        $this->actingAs($this->s['student']->user)->fromDevice($this->s['deviceToken'])->getJson($this->at($this->s['school'], 'api/dashboard'))
            ->assertJsonPath('is_school_day', false)->assertJsonPath('holiday.name', 'Libur Semester Gasal')->assertJsonPath('holiday.end', '2027-01-02');

        // Setelah libur: hari sekolah normal lagi.
        $this->at_('2027-01-04 10:00');
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(1, $this->rows());
    }

    public function test_libur_per_tingkat_hanya_melewati_kelas_tingkat_itu(): void
    {
        $xi = $this->tenant()->run($this->s['school'], function () {
            $c = Classroom::create(['name' => 'XI-TKJ 1', 'grade' => 'XI']);
            Student::create(['user_id' => \App\Models\User::factory()->create(['role' => \App\Enums\Role::Student, 'username' => '2001'])->id, 'nis' => '2001', 'name' => 'Bagas', 'classroom_id' => $c->id]);

            return $c;
        });
        $this->at_('2026-11-02 10:00');
        $this->addHoliday(['name' => 'PKL kelas XI', 'kind' => 'sekolah', 'start' => '2026-11-03', 'end' => '2026-11-04', 'grades' => ['XI']])->assertCreated();

        $this->at_('2026-11-03 08:40');
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $rows = Attendance::query()->withoutGlobalScopes()->pluck('classroom_id')->all();
        $this->assertSame([$this->s['classroom']->id], $rows, 'kelas X tetap dicatat, kelas XI (PKL) dilewati');
        $this->assertNotContains($xi->id, $rows);

        // Siswa kelas X tidak terkena libur tingkat XI.
        $this->scan()->assertOk();
    }

    public function test_libur_mundur_menghapus_alpa_otomatis_saja_dan_rekap_tidak_menghitung(): void
    {
        $this->at_('2026-11-03 10:00');
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $other = $this->tenant()->run($this->s['school'], function () {
            $c = Classroom::query()->first();
            $s = Student::create(['user_id' => \App\Models\User::factory()->create(['role' => \App\Enums\Role::Student, 'username' => '1002'])->id, 'nis' => '1002', 'name' => 'Citra', 'classroom_id' => $c->id]);

            return Attendance::create(['student_id' => $s->id, 'classroom_id' => $c->id, 'date' => '2026-11-03', 'status' => 'S', 'method' => 'manual']);
        });
        $this->assertSame(2, $this->rows());

        $this->actingAs($this->s['admin'])->getJson($this->at($this->s['school'], 'api/holidays/auto-absent?start=2026-11-03'))->assertOk()->assertJsonPath('count', 1);
        $this->addHoliday(['name' => 'Libur mendadak', 'kind' => 'sekolah', 'start' => '2026-11-03', 'clear_auto' => true])
            ->assertCreated()->assertJsonPath('cleared', 1);
        $this->assertSame(1, $this->rows());
        $this->assertTrue(Attendance::query()->withoutGlobalScopes()->whereKey($other->id)->exists(), 'Sakit (manual) tidak disentuh');

        // Rekap November: 3 Nov tidak dihitung hari efektif, tampil sebagai libur.
        $this->at_('2026-11-30 12:00');
        $r = $this->actingAs($this->s['admin'])->getJson($this->at($this->s['school'], 'api/classrooms/'.$this->s['classroom']->id.'/attendance-recap?bulan=2026-11'))->assertOk();
        $day = collect($r->json('dates'))->firstWhere('date', '2026-11-03');
        $this->assertFalse($day['school_day']);
        $this->assertSame('Libur mendadak', $day['holiday']);
        $this->assertSame(0, $r->json('totals.S'), 'catatan pada tanggal libur tidak dihitung');
    }

    public function test_daftar_saran_dan_hapus_libur_hanya_admin(): void
    {
        $this->at_('2026-12-15 10:00');
        $this->s['school']->forceFill(['settings' => array_merge($this->s['school']->settings ?? [], [
            'semester_calendar' => ['year' => '2026/2027', 'gasal_start' => '2026-07-13', 'gasal_end' => '2026-12-19', 'genap_start' => '2027-01-04', 'genap_end' => '2027-06-26'],
        ])])->save();

        $res = $this->actingAs($this->s['admin'])->getJson($this->at($this->s['school'], 'api/holidays'))->assertOk()
            ->assertJsonPath('suggestion.start', '2026-12-21')->assertJsonPath('suggestion.end', '2027-01-01')->assertJsonPath('suggestion.school_days', 10);

        $id = $this->addHoliday(['name' => 'Libur Semester Gasal', 'start' => '2026-12-21', 'end' => '2027-01-01'])->assertCreated()->json('holiday.id');
        $this->actingAs($this->s['admin'])->getJson($this->at($this->s['school'], 'api/holidays'))->assertOk()
            ->assertJsonPath('suggestion', null)->assertJsonCount(1, 'holidays')->assertJsonPath('holidays.0.school_days', 10);

        $this->actingAs($this->s['teacher']->user)->postJson($this->at($this->s['school'], 'api/holidays'), ['name' => 'x', 'kind' => 'sekolah', 'start' => '2026-12-01'])->assertForbidden();
        $this->addHoliday(['name' => 'Salah', 'start' => '2026-12-10', 'end' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('end');

        $this->actingAs($this->s['admin'])->deleteJson($this->at($this->s['school'], 'api/holidays/'.$id))->assertOk();
        $this->assertSame([], $this->s['school']->fresh()->holidays());
    }
}
