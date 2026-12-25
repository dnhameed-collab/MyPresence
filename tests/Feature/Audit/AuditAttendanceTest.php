<?php

namespace Tests\Feature\Audit;

use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Schedule;
use App\Services\ClassQrCode;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class AuditAttendanceTest extends TestCase
{
    /** Kelas punya jadwal tetapi tidak ada pelajaran hari Selasa: siswa tidak bisa scan, jadi tidak dicatat Alpa otomatis. */
    public function test_tidak_alpa_otomatis_untuk_kelas_tanpa_pelajaran_hari_itu(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkaudit']);
        $this->tenant()->run($s['school'], fn () => Schedule::create([
            'classroom_id' => $s['classroom']->id, 'teacher_id' => $s['teacher']->id, 'day' => 1, 'period_start' => 1, 'period_count' => 2, 'subject' => 'Matematika',
        ]));
        $this->tenant()->forget();
        // Selasa 3 Nov 2026 (kelas hanya ada pelajaran Senin)
        $this->travelTo(CarbonImmutable::parse('2026-11-03 07:40', 'Asia/Jakarta'));
        $code = $this->tenant()->run($s['school'], fn () => app(ClassQrCode::class)->current($s['classroom'])['payload']);
        $this->tenant()->forget();
        $this->actingAs($s['student']->user)->fromDevice($s['deviceToken'])->postJson($this->at($s['school'], 'api/attendance/scan'), ['code' => $code])
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Tidak ada jam pelajaran untuk kelasmu hari ini.');

        $this->travelTo(CarbonImmutable::parse('2026-11-03 09:00', 'Asia/Jakarta'));
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(0, Attendance::query()->withoutGlobalScopes()->count(), 'siswa yang memang tidak bisa scan hari ini tidak dicatat alpa');

        // Senin (ada pelajaran): tetap dicatat alpa setelah batas.
        $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00', 'Asia/Jakarta'));
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(1, Attendance::query()->withoutGlobalScopes()->where('status', 'A')->count());
    }

    /** QR kelas & presensi harian: guru hanya untuk kelas yang ia ajar atau walikan; admin semua kelas. */
    public function test_qr_kelas_hanya_untuk_guru_pengajar_atau_wali(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkaudit2']);
        $c = $s['classroom']->id;
        $guru = fn () => $this->actingAs($s['teacher']->user);
        $guru()->getJson($this->at($s['school'], "api/classrooms/$c/qr"))->assertForbidden();
        $guru()->get($this->at($s['school'], "api/classrooms/$c/qr.svg"))->assertForbidden();
        $guru()->getJson($this->at($s['school'], "api/classrooms/$c/attendance"))->assertForbidden();
        $this->actingAs($s['admin'])->getJson($this->at($s['school'], "api/classrooms/$c/qr"))->assertOk()->assertJsonStructure(['payload']);

        $this->tenant()->run($s['school'], fn () => Schedule::create([
            'classroom_id' => $c, 'teacher_id' => $s['teacher']->id, 'day' => 1, 'period_start' => 1, 'period_count' => 2, 'subject' => 'Matematika',
        ]));
        $this->tenant()->forget();
        $guru()->getJson($this->at($s['school'], "api/classrooms/$c/qr"))->assertOk()->assertJsonStructure(['payload']);
        $guru()->getJson($this->at($s['school'], "api/classrooms/$c/attendance"))->assertOk();
    }

    /** Koreksi Hadir-terlambat menjadi Sakit: tanda terlambat dihapus. */
    public function test_koreksi_ke_sakit_menghapus_terlambat(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkaudit3']);
        $this->travelTo(CarbonImmutable::parse('2026-11-03 08:45', 'Asia/Jakarta'));
        $code = $this->tenant()->run($s['school'], fn () => app(ClassQrCode::class)->current($s['classroom'])['payload']);
        $this->tenant()->forget();
        $this->actingAs($s['student']->user)->fromDevice($s['deviceToken'])->postJson($this->at($s['school'], 'api/attendance/scan'), ['code' => $code])
            ->assertOk()->assertJsonPath('attendance.is_late', true);
        $this->actingAs($s['admin'])->putJson($this->at($s['school'], 'api/students/'.$s['student']->id.'/attendance'), ['status' => 'S'])->assertOk();
        $a = Attendance::query()->withoutGlobalScopes()->sole();
        $this->assertSame('S', $a->status->value);
        $this->assertFalse((bool) $a->is_late, 'koreksi ke Sakit menghapus tanda terlambat');
    }
}
