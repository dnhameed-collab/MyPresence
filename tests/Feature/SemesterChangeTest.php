<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Schedule;
use App\Models\SemesterSwitch;
use App\Models\UserNotification;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Kalender semester diisi manual + pergantian Gasal → Genap (langsung, terjadwal, otomatis) + kunci nilai + batal 7 hari. */
class SemesterChangeTest extends TestCase
{
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // banyak langkah berisiko dalam satu tes
        $this->travelTo(Carbon::parse('2026-12-14 09:00', 'Asia/Jakarta'));
        $this->s = $this->makeSchool(['subdomain' => 'smkn1', 'level' => 'sma']);
        $school = $this->s['school'];
        $school->forceFill(['settings' => array_replace($school->settings ?? [], ['academic_year' => '2026/2027', 'semester' => 'Gasal', 'year_start' => '07-01'])])->save();
        $this->tenant()->run($school, fn () => Schedule::create(['classroom_id' => $this->s['classroom']->id, 'teacher_id' => $this->s['teacher']->id, 'subject' => 'Matematika', 'day' => 1, 'period_start' => 1, 'period_count' => 2]));
        $this->tenant()->forget();
    }

    private function cal(array $o = [], string $mode = 'manual'): array
    {
        $d = array_replace(['gasal_start' => '2026-07-13', 'gasal_end' => '2026-12-19', 'genap_start' => '2027-01-05', 'genap_end' => '2027-06-26'], $o);
        $cal = [];
        foreach ($d as $k => $v) {
            [$y, $m, $dd] = explode('-', $v);
            $cal[$k] = ['d' => (int) $dd, 'm' => (int) $m, 'y' => (int) $y];
        }

        return ['cal' => $cal, 'mode' => $mode];
    }

    private function admin()
    {
        return $this->actingAs($this->s['admin']);
    }

    private function url(string $p): string
    {
        return $this->at($this->s['school'], $p);
    }

    public function test_kalender_semester_divalidasi_dan_disimpan(): void
    {
        $this->admin()->get($this->url('tahun-ajaran'))->assertOk()->assertSee('Kalender semester tahun ajaran 2026/2027')->assertSee('Belum disimpan');

        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal(['gasal_end' => '2027-02-30']))->assertSessionHasErrors('cal.gasal_end');
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal(['genap_start' => '2026-12-10']))->assertSessionHasErrors('cal.genap_start');
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal(['genap_end' => '2027-07-10']))->assertSessionHasErrors('cal.genap_end');
        $this->assertNull($this->s['school']->fresh()->semesterCalendar());

        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal())->assertSessionHasNoErrors();
        $cal = $this->s['school']->fresh()->semesterCalendar();
        $this->assertSame(['2026-07-13', '2026-12-19', '2027-01-05', '2027-06-26', 'manual'], [$cal['gasal_start'], $cal['gasal_end'], $cal['genap_start'], $cal['genap_end'], $cal['mode']]);
        $this->assertSame('Gasal', $this->s['school']->fresh()->currentSemester());
        $this->admin()->get($this->url('tahun-ajaran'))->assertOk()->assertSee('Mulai semester Genap 2026/2027')->assertSee('Tersimpan');
        $this->assertTrue(AuditLog::query()->where('action', 'term.calendar')->exists());
    }

    public function test_mulai_genap_sekarang_kunci_nilai_arsip_jadwal_lalu_batalkan(): void
    {
        $school = $this->s['school'];
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal())->assertSessionHasNoErrors();

        // Buku nilai Gasal sebelum pergantian.
        $this->tenant()->forget();
        $guru = fn () => $this->actingAs($this->s['teacher']->user);
        $id = $guru()->postJson($this->url('api/grade-books'), ['classroom_id' => $this->s['classroom']->id, 'subject' => 'Matematika'])->assertOk()->json('id');
        $sid = $this->s['student']->id;
        $guru()->putJson($this->url("api/grade-books/$id/entries"), ['rows' => [['student_id' => $sid, 'lm' => [80]]]])->assertOk();

        $this->admin()->post($this->url('tahun-ajaran/semester-genap'), ['when' => 'now', 'lock' => 'kunci', 'schedules' => 'arsip', 'notify' => 1, 'confirm' => 'salah'])->assertSessionHasErrors('confirm');
        $this->admin()->post($this->url('tahun-ajaran/semester-genap'), ['when' => 'now', 'lock' => 'kunci', 'schedules' => 'arsip', 'notify' => 1, 'confirm' => 'genap'])->assertSessionHasNoErrors();

        $school->refresh();
        $this->assertSame('Genap 2026/2027', $school->currentTerm());
        $cal = $school->semesterCalendar();
        $this->assertSame('2026-12-13', $cal['gasal_end']);   // Gasal dipersingkat sampai kemarin
        $this->assertSame('2026-12-14', $cal['genap_start']);
        $this->assertTrue($school->termLocked('Gasal 2026/2027'));
        $this->tenant()->run($school, fn () => $this->assertSame(0, Schedule::query()->count()));
        $this->assertTrue(UserNotification::query()->where('user_id', $this->s['student']->user_id)->where('type', 'term_changed')->exists());

        // Nilai Gasal terkunci: hanya lihat.
        $this->tenant()->forget();
        $guru()->getJson($this->url("api/grade-books/$id"))->assertOk()->assertJsonPath('can_edit', false)->assertJsonPath('locked', true);
        $guru()->putJson($this->url("api/grade-books/$id/entries"), ['rows' => [['student_id' => $sid, 'lm' => [95]]]])->assertStatus(422);

        // Admin membuka kunci untuk perbaikan.
        $this->admin()->post($this->url('tahun-ajaran/kunci-nilai'), ['term' => 'Gasal 2026/2027', 'locked' => 0])->assertSessionHasNoErrors();
        $this->tenant()->forget();
        $guru()->putJson($this->url("api/grade-books/$id/entries"), ['rows' => [['student_id' => $sid, 'lm' => [95]]]])->assertOk();

        // Tidak bisa mulai Genap dua kali.
        $this->admin()->post($this->url('tahun-ajaran/semester-genap'), ['when' => 'now', 'lock' => 'kunci', 'schedules' => 'tetap', 'confirm' => 'GENAP'])->assertSessionHasErrors('semester');

        $this->admin()->get($this->url('tahun-ajaran?tab=riwayat'))->assertOk()->assertSee('Gasal → Genap');
        $sw = $this->tenant()->run($school, fn () => SemesterSwitch::query()->latest('id')->first());
        $this->admin()->post($this->url("tahun-ajaran/semester/{$sw->id}/batal"), ['confirm' => 'GENAP'])->assertRedirect()->assertSessionHasNoErrors();

        $school->refresh();
        $this->assertSame('Gasal 2026/2027', $school->currentTerm());
        $this->assertSame('2026-12-19', $school->semesterCalendar()['gasal_end']);
        $this->assertSame('manual', $school->semesterCalendar()['mode']);
        $this->assertFalse($school->termLocked('Gasal 2026/2027'));
        $this->tenant()->run($school, fn () => $this->assertSame(1, Schedule::query()->count()));
        $this->assertNotNull($sw->fresh()->undone_at);
    }

    public function test_pergantian_terjadwal_dan_otomatis_oleh_tugas_harian(): void
    {
        $school = $this->s['school'];
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal())->assertSessionHasNoErrors();
        $this->admin()->post($this->url('tahun-ajaran/semester-genap'), ['when' => 'jadwal', 'lock' => 'buka', 'schedules' => 'tetap', 'confirm' => 'GENAP'])->assertSessionHasNoErrors();
        $this->assertSame('Gasal', $school->fresh()->currentSemester());
        $this->assertSame('buka', $school->fresh()->semesterCalendar()['scheduled']['lock']);

        // Sebelum tanggalnya: tetap Gasal.
        $this->travelTo(Carbon::parse('2027-01-04 07:20', 'Asia/Jakarta'));
        $this->artisan('lifecycle:daily')->assertSuccessful();
        $this->assertSame('Gasal', $school->fresh()->currentSemester());

        // Hari-H: pindah otomatis dengan pilihan yang dijadwalkan.
        $this->travelTo(Carbon::parse('2027-01-05 07:20', 'Asia/Jakarta'));
        $this->artisan('lifecycle:daily')->assertSuccessful();
        $school->refresh();
        $this->assertSame('Genap', $school->currentSemester());
        $this->assertFalse($school->termLocked('Gasal 2026/2027'));
        $this->assertNull($school->semesterCalendar()['scheduled']);
        $this->assertSame('2026-12-19', $school->semesterCalendar()['gasal_end']);
        $sw = $this->tenant()->run($school, fn () => SemesterSwitch::query()->first());
        $this->assertTrue($sw->automatic);
        $this->assertTrue(UserNotification::query()->where('user_id', $this->s['admin']->id)->where('type', 'term_changed')->exists());
    }

    public function test_mode_otomatis_tanpa_jadwal_dan_pengingat_manual(): void
    {
        $school = $this->s['school'];
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal())->assertSessionHasNoErrors();

        // Manual: pengingat H-7.
        $this->travelTo(Carbon::parse('2026-12-29 07:20', 'Asia/Jakarta'));
        $this->artisan('lifecycle:daily')->assertSuccessful();
        $this->assertTrue(UserNotification::query()->where('user_id', $this->s['admin']->id)->where('type', 'term_reminder')->exists());
        $this->assertSame('Gasal', $school->fresh()->currentSemester());

        // Otomatis: pindah pada awal Genap dengan pilihan bawaan (nilai Gasal dikunci, jadwal tetap).
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal([], 'auto'))->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2027-01-06 07:20', 'Asia/Jakarta'));
        $this->artisan('lifecycle:daily')->assertSuccessful();
        $school->refresh();
        $this->assertSame('Genap', $school->currentSemester());
        $this->assertTrue($school->termLocked('Gasal 2026/2027'));
        $this->tenant()->run($school, fn () => $this->assertSame(1, Schedule::query()->count()));

        // Setelah Genap: tanggal Gasal tidak bisa diubah lagi, Genap masih bisa.
        $this->admin()->post($this->url('tahun-ajaran/kalender'), $this->cal(['gasal_start' => '2026-07-20', 'genap_end' => '2027-06-19'], 'auto'))->assertSessionHasNoErrors();
        $cal = $school->fresh()->semesterCalendar();
        $this->assertSame(['2026-07-13', '2027-06-19'], [$cal['gasal_start'], $cal['genap_end']]);
    }
}
