<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Services\ClassQrCode;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkn1']);
    }

    private function at_(string $localTime, string $tz = 'Asia/Jakarta'): void
    {
        $this->travelTo(CarbonImmutable::parse($localTime, $tz));
    }

    private function scan(?string $code = null)
    {
        $code ??= app(ClassQrCode::class)->current($this->s['classroom'])['payload'];

        return $this->actingAs($this->s['student']->user)->fromDevice($this->s['deviceToken'])->postJson($this->at($this->s['school'], 'api/attendance/scan'), ['code' => $code]);
    }

    public function test_scan_sebelum_batas_tercatat_hadir_tepat_waktu(): void
    {
        $this->at_('2026-11-03 07:40');
        $this->scan()->assertOk()->assertJsonPath('attendance.status', 'H')->assertJsonPath('attendance.is_late', false)
            ->assertJsonPath('attendance.time', '07:40');
    }

    public function test_scan_setelah_batas_tercatat_terlambat(): void
    {
        $this->at_('2026-11-03 08:45');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', true);
    }

    public function test_jam_batas_terlambat_sesudah_apel_dan_jumat_punya_jam_sendiri(): void
    {
        $this->tenant()->run($this->s['school'], function () {
            \App\Models\LessonPeriod::create(['label' => '1', 'starts_at' => '07:10', 'ends_at' => '07:40', 'day' => 5, 'sort' => 10]);
            \App\Models\LessonPeriod::create(['label' => '2', 'starts_at' => '07:40', 'ends_at' => '08:10', 'day' => 5, 'sort' => 11]);
        });
        $this->actingAs($this->s['admin'])->putJson($this->at($this->s['school'], 'api/settings/attendance'), ['late_time' => '07:15', 'late_times' => [5 => '07:00']])
            ->assertOk()->assertJsonPath('late_time', '07:15')->assertJsonPath('late_times.5', '07:00');

        // Selasa: scan dibuka 30 menit sebelum 07:15, terlambat setelah 07:15 (walau jam ke-1 baru 07:55).
        $this->at_('2026-11-03 06:50');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', false);
        $this->tenant()->run($this->s['school'], fn () => Attendance::query()->delete());
        $this->at_('2026-11-03 07:20');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', true);

        // Jumat: jam KBM khusus (mulai 07:10) dan batas terlambat 07:00.
        $this->at_('2026-11-06 06:55');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', false);
        $this->tenant()->run($this->s['school'], fn () => Attendance::query()->delete());
        $this->at_('2026-11-06 07:05');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', true);
        $this->actingAs($this->s['student']->user)->fromDevice($this->s['deviceToken'])->getJson($this->at($this->s['school'], 'api/attendance/mine'))
            ->assertJsonPath('late_at', '07:00')->assertJsonPath('cutoff', '07:40');
    }

    public function test_jam_absensi_siswa_scan_dibuka_dan_toleransi_jumat(): void
    {
        $this->tenant()->run($this->s['school'], function () {
            \App\Models\LessonPeriod::create(['label' => '1', 'starts_at' => '07:10', 'ends_at' => '07:40', 'day' => 5, 'sort' => 10]);
            \App\Models\LessonPeriod::create(['label' => '2', 'starts_at' => '07:40', 'ends_at' => '08:10', 'day' => 5, 'sort' => 11]);
        });
        // Senin–Kamis: absensi 07:15 tanpa toleransi. Jumat: 07:00 + toleransi 15 menit (= terlambat setelah 07:15). Scan dibuka 06:15.
        $this->actingAs($this->s['admin'])->putJson($this->at($this->s['school'], 'api/settings/attendance'), [
            'open_time' => '06:15', 'late_time' => '07:15', 'late_tolerance' => 0, 'late_times' => [5 => '07:00'], 'late_tolerances' => [5 => 15],
        ])->assertOk()->assertJsonPath('open_time', '06:15')->assertJsonPath('late_tolerance', 0)->assertJsonPath('late_tolerances.5', 15);

        // Selasa 06:10: belum dibuka; 06:20 tepat waktu.
        $this->at_('2026-11-03 06:10');
        $this->scan()->assertStatus(422)->assertJsonPath('errors.code.0', 'Scan dibuka mulai pukul 06:15.');
        $this->at_('2026-11-03 06:20');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', false);
        $this->tenant()->run($this->s['school'], fn () => Attendance::query()->delete());
        $this->at_('2026-11-03 07:16');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', true);

        // Jumat 07:10 masih dalam toleransi, 07:16 terlambat.
        $this->tenant()->run($this->s['school'], fn () => Attendance::query()->delete());
        $this->at_('2026-11-06 07:10');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', false);
        $this->actingAs($this->s['student']->user)->fromDevice($this->s['deviceToken'])->getJson($this->at($this->s['school'], 'api/attendance/mine'))
            ->assertJsonPath('late_at', '07:15')->assertJsonPath('absen_time', '07:00')->assertJsonPath('late_tolerance', 15)
            ->assertJsonPath('scan_windows.0.from', '06:15');
        $this->tenant()->run($this->s['school'], fn () => Attendance::query()->delete());
        $this->at_('2026-11-06 07:16');
        $this->scan()->assertOk()->assertJsonPath('attendance.is_late', true);
    }

    public function test_jam_kbm_lama_apel_dan_pembiasaan_tidak_lagi_dihitung_jam_ke(): void
    {
        // Data live: Apel Pagi & Pembiasaan tersimpan sebagai jam pelajaran; keterangan baris berikutnya 1, 2, 3.
        $this->tenant()->run($this->s['school'], function () {
            \App\Models\LessonPeriod::query()->delete();
            foreach ([['1', '06:45', '07:15'], ['2', '07:15', '07:55'], ['1', '07:55', '08:30'], ['2', '08:30', '09:05'], ['3', '09:05', '09:40']] as $i => [$l, $a, $b]) {
                \App\Models\LessonPeriod::create(['label' => $l, 'starts_at' => $a, 'ends_at' => $b, 'sort' => $i + 1]);
            }
            \App\Models\LessonPeriod::create(['label' => 'Istirahat', 'starts_at' => '09:40', 'ends_at' => '09:55', 'is_break' => true, 'sort' => 6]);
            \App\Models\LessonPeriod::create(['label' => '4', 'starts_at' => '09:55', 'ends_at' => '10:30', 'sort' => 7]);
        });

        $this->assertSame(2, \App\Support\JamKbmNumbering::fix());
        $this->assertSame(0, \App\Support\JamKbmNumbering::fix());

        $this->tenant()->run($this->s['school'], function () {
            $p = app(\App\Services\Timetable::class)->periods();
            $this->assertSame(['Apel Pagi', 'Pembiasaan'], [$p[0]['label'], $p[1]['label']]);
            $this->assertTrue($p[0]['is_break'] && $p[1]['is_break']);
            $this->assertSame([1, '07:55'], [$p[2]['n'], $p[2]['from']]);
            $this->assertSame(['07:55', '08:30'], app(\App\Services\Timetable::class)->span(1, 1, 2));
            $this->assertSame([4, '09:55'], [$p[6]['n'], $p[6]['from']]);
        });
    }

    public function test_scan_dua_kali_ditolak(): void
    {
        $this->at_('2026-11-03 07:40');
        $this->scan()->assertOk();
        $this->scan()->assertStatus(422);
    }

    public function test_mode_dinamis_qr_kedaluwarsa_ditolak_tetapi_langkah_sebelumnya_masih_diterima(): void
    {
        $this->s['school']->update(['settings' => ['attendance' => ['qr_mode' => 'dynamic', 'networks' => [['cidr' => '127.0.0.1/32']]]]]);
        $this->at_('2026-11-03 07:40:00');
        $old = app(ClassQrCode::class)->current($this->s['classroom'], 'dynamic')['payload'];

        $this->at_('2026-11-03 07:40:35'); // satu langkah kemudian: masih diterima
        $this->scan($old)->assertOk();

        Attendance::query()->withoutGlobalScopes()->delete();
        $this->at_('2026-11-03 07:42:00'); // beberapa langkah kemudian: ditolak
        $this->scan($old)->assertStatus(422);
    }

    public function test_perbarui_qr_membatalkan_kode_lama(): void
    {
        $this->at_('2026-11-03 07:40');
        $old = app(ClassQrCode::class)->current($this->s['classroom'])['payload'];

        $this->actingAs($this->s['admin'])->postJson($this->at($this->s['school'], 'api/classrooms/'.$this->s['classroom']->id.'/qr/rotate'))
            ->assertOk()->assertJsonPath('mode', 'static');
        $this->s['classroom']->refresh();

        $this->scan($old)->assertStatus(422);
    }

    public function test_hari_libur_tidak_bisa_scan(): void
    {
        $this->at_('2026-11-08 07:40'); // Minggu
        $this->scan()->assertStatus(422)->assertJsonPath('errors.code.0', 'Hari ini bukan hari sekolah.');
    }

    public function test_alpa_otomatis_setelah_batas_lalu_scan_menjadi_hadir_terlambat(): void
    {
        $this->at_('2026-11-03 08:20');
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(0, Attendance::query()->withoutGlobalScopes()->count(), 'belum lewat batas');

        $this->at_('2026-11-03 08:35');
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->artisan('attendance:mark-absent')->assertSuccessful(); // idempoten
        $a = Attendance::query()->withoutGlobalScopes()->sole();
        $this->assertSame('A', $a->status->value);
        $this->assertSame('auto', $a->method->value);

        $this->scan()->assertOk()->assertJsonPath('attendance.status', 'H')->assertJsonPath('attendance.is_late', true);
    }

    public function test_alpa_otomatis_mengikuti_zona_waktu_masing_masing_sekolah(): void
    {
        $papua = $this->makeSchool(['subdomain' => 'sman1jayapura', 'timezone' => 'Asia/Jayapura']); // WIT = WIB + 2 jam

        // 07:30 WIB = 09:30 WIT: Jakarta belum lewat batas 08:30, Jayapura sudah.
        $this->at_('2026-11-03 07:30');
        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $bySchool = Attendance::query()->withoutGlobalScopes()->pluck('school_id')->all();
        $this->assertSame([$papua['school']->id], $bySchool);
    }

    public function test_guru_hanya_bisa_koreksi_ke_h_s_i(): void
    {
        $this->at_('2026-11-03 09:00');
        $url = $this->at($this->s['school'], 'api/students/'.$this->s['student']->id.'/attendance');

        // Guru yang tidak mengajar / bukan wali kelas siswa ini ditolak.
        $this->actingAs($this->s['teacher']->user)->putJson($url, ['status' => 'S'])->assertForbidden();

        // Setelah mengajar kelas itu (Jadwal), guru boleh mengoreksi.
        $this->tenant()->run($this->s['school'], fn () => \App\Models\Schedule::create([
            'classroom_id' => $this->s['classroom']->id, 'teacher_id' => $this->s['teacher']->id, 'day' => 1, 'period_start' => 1, 'period_count' => 2, 'subject' => 'Matematika',
        ]));
        $this->tenant()->forget();
        $this->actingAs($this->s['teacher']->user);

        $this->putJson($url, ['status' => 'A'])->assertStatus(422);
        $this->putJson($url, ['status' => 'S', 'note' => 'Surat dokter'])->assertOk()->assertJsonPath('attendance.status', 'S')
            ->assertJsonPath('attendance.method', 'manual');
    }

    public function test_rekap_kelas_dan_riwayat_siswa(): void
    {
        $this->at_('2026-11-03 07:40');
        $this->scan()->assertOk();
        // Presensi harian kelas: guru yang mengajar di kelas itu (atau wali kelas).
        $this->tenant()->run($this->s['school'], fn () => \App\Models\Schedule::create([
            'classroom_id' => $this->s['classroom']->id, 'teacher_id' => $this->s['teacher']->id, 'day' => 2, 'period_start' => 1, 'period_count' => 2, 'subject' => 'Matematika',
        ]));
        $this->tenant()->forget();

        $this->actingAs($this->s['teacher']->user)
            ->getJson($this->at($this->s['school'], 'api/classrooms/'.$this->s['classroom']->id.'/attendance'))
            ->assertOk()->assertJsonPath('summary.H', 1)->assertJsonPath('summary.total', 1);

        $this->actingAs($this->s['student']->user)->getJson($this->at($this->s['school'], 'api/attendance/mine'))
            ->assertOk()->assertJsonPath('cutoff', '08:30')->assertJsonPath('today.status', 'H');
    }

    public function test_siswa_tidak_bisa_membuka_qr_atau_data_admin(): void
    {
        $this->actingAs($this->s['student']->user);
        $this->getJson($this->at($this->s['school'], 'api/classrooms/'.$this->s['classroom']->id.'/qr'))->assertForbidden();
        $this->getJson($this->at($this->s['school'], 'api/students'))->assertForbidden();
    }
}
