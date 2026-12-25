<?php

namespace Tests\Feature\Programs;

use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Extracurricular;
use App\Models\ExtracurricularMember;
use App\Models\LegerEntry;
use App\Models\School;
use App\Services\LegerService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Nilai ekskul langsung masuk rapor saat koordinator mengirim; ketidakhadiran dari rekap absensi dan bisa dikoreksi wali kelas. */
class EkskulRaporTest extends TestCase
{
    private array $s;

    private int $voli;

    private int $mid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Jakarta'));
        $this->s = $this->makeSchool(['subdomain' => 'smkek', 'name' => 'SMK Contoh']);
        $this->in(function () {
            $this->s['classroom']->update(['homeroom_teacher_id' => $this->s['teacher']->id, 'grade' => 'X']);
            $this->setting('leger.structure', ['subjects' => [['name' => 'Matematika', 'mastered' => '', 'needs' => '']], 'extracurriculars' => ['PRAMUKA', 'BOLA VOLLY', 'FUTSAL & SEPAK BOLA', 'PMR']]);
            $this->setting('semester', 'Gasal');
            $this->voli = Extracurricular::create(['name' => 'Bola Voli', 'teacher_id' => $this->s['teacher']->id])->id;
            $this->mid = ExtracurricularMember::create(['extracurricular_id' => $this->voli, 'student_id' => $this->s['student']->id, 'academic_year' => '2026/2027', 'status' => 'aktif'])->id;
        });
        $this->actingAs($this->s['admin'])->postJson($this->api('leger/distribute'))->assertOk();
    }

    private function in(\Closure $f): mixed
    {
        $r = $this->tenant()->run($this->s['school'], $f);
        $this->tenant()->forget();

        return $r;
    }

    private function setting(string $k, mixed $v): void
    {
        $school = School::find($this->s['school']->id);
        $x = $school->settings ?? [];
        data_set($x, $k, $v);
        $school->forceFill(['settings' => $x])->save();
    }

    private function api(string $p): string
    {
        return $this->at($this->s['school'], 'api/'.$p);
    }

    private function guru()
    {
        return $this->actingAs($this->s['teacher']->user);
    }

    private function row(): array
    {
        return $this->guru()->getJson($this->sheetUrl())->assertOk()->json('rows.0');
    }

    private function sheetUrl(): string
    {
        return $this->api('leger/classes/'.$this->s['classroom']->id);
    }

    private function isi(array $d)
    {
        return $this->guru()->putJson($this->sheetUrl().'/students/'.$this->s['student']->id, $d);
    }

    private function grade(?string $g): void
    {
        $this->guru()->putJson($this->api("ekskul/{$this->voli}/members/{$this->mid}"), ['grade' => $g])->assertOk();
    }

    private function send()
    {
        return $this->guru()->postJson($this->api("ekskul/{$this->voli}/leger"));
    }

    public function test_draf_tidak_tampil_lalu_langsung_masuk_rapor_dengan_nama_master(): void
    {
        $this->grade('D');
        $this->assertSame(['', '', '', ''], $this->row()['extras']);
        $this->guru()->getJson($this->api('ekskul/'.$this->voli))->assertJsonPath('leger.columns', ['BOLA VOLLY'])->assertJsonPath('members.0.sent', null)->assertJsonPath('leger.lock', null);

        $this->send()->assertOk()->assertJsonPath('sent', 1);
        $r = $this->row();
        $this->assertSame(['', 'D', '', ''], $r['extras']);
        $this->assertSame([1], $r['extras_sent']);
        $this->guru()->get($this->at($this->s['school'], 'rapor/'.$this->s['classroom']->id))->assertOk()->assertSee('Melaksanakan BOLA VOLLY dengan kurang baik');
        $this->send()->assertStatus(422); // tidak ada perubahan

        // Diubah: rapor tetap nilai lama sampai dikirim ulang.
        $this->grade('A');
        $this->assertSame('D', $this->row()['extras'][1]);
        $this->send()->assertOk();
        $this->assertSame('A', $this->row()['extras'][1]);

        // Dikosongkan lalu dikirim: hilang dari rapor.
        $this->grade(null);
        $this->send()->assertOk();
        $this->assertSame('', $this->row()['extras'][1]);
    }

    public function test_isian_wali_tidak_membekukan_nilai_koordinator(): void
    {
        $this->grade('B');
        $this->send()->assertOk();
        // Wali mengisi PMR (tanpa koordinator) dengan mengirim seluruh baris; kolom voli milik koordinator diabaikan.
        $this->isi(['extras' => ['', 'C', '', 'A']])->assertOk();
        $this->assertSame(['', 'B', '', 'A'], $this->row()['extras']);
        $this->grade('A');
        $this->send()->assertOk();
        $this->assertSame(['', 'A', '', 'A'], $this->row()['extras']);
        $this->grade(null);
        $this->send()->assertOk();
        $this->assertSame(['', '', '', 'A'], $this->row()['extras']);
        // Kolom milik koordinator tidak bisa diisi wali, tetapi isian lama masih bisa dihapus.
        $this->isi(['extras' => ['', 'C', '', 'A']])->assertOk();
        $this->assertSame('', $this->row()['extras'][1]);
        $this->in(fn () => LegerEntry::query()->firstOrFail()->update(['extras' => ['', 'C', '', '']]));
        $this->isi(['extras' => ['', 'C', '', 'B']])->assertOk();
        $this->assertSame(['', 'C', '', 'B'], $this->row()['extras']);
        $this->isi(['extras' => ['', '', '', 'B']])->assertOk();
        $this->assertSame(['', '', '', 'B'], $this->row()['extras']);
    }

    public function test_pencocokan_nama_ekskul(): void
    {
        $this->in(function () {
            $cols = ['PRAMUKA', 'SENI TARI', 'TARI', 'BOLA VOLLY', 'FUTSAL & SEPAK BOLA', 'BELADIRI', 'PASKIBRA', 'CEC (CBM English Club)', 'Olah Raga'];
            $col = fn (string $n, ?string $l = null) => ($j = app(LegerService::class)->extraColumn($cols, new Extracurricular(['name' => $n, 'leger_name' => $l]))) === null ? null : $cols[$j];
            foreach (['pramuka' => 'PRAMUKA', 'Tari' => 'TARI', 'Seni Tari' => 'SENI TARI', 'Bola Voli' => 'BOLA VOLLY', 'Voli' => 'BOLA VOLLY', 'Volleyball' => 'BOLA VOLLY', 'Futsal' => 'FUTSAL & SEPAK BOLA',
                'Bela Diri' => 'BELADIRI', 'Paskibraka' => 'PASKIBRA', 'English Club' => 'CEC (CBM English Club)', 'Olahraga' => 'Olah Raga', 'Robotik' => null, 'Bola' => null] as $n => $want) {
                $this->assertSame($want, $col($n), $n);
            }
            $this->assertSame('TARI', $col('Robotik', 'TARI'));
        });
    }

    public function test_nama_tidak_ada_di_master_dipilih_koordinator(): void
    {
        $this->in(fn () => Extracurricular::query()->update(['name' => 'Robotik']));
        $this->grade('A');
        $this->send()->assertStatus(422);
        $this->guru()->getJson($this->api('ekskul/'.$this->voli))->assertJsonPath('leger.missing_grades', ['X']);
        $this->guru()->putJson($this->api("ekskul/{$this->voli}/leger"), ['name' => 'Ngawur'])->assertStatus(422);
        $this->guru()->putJson($this->api("ekskul/{$this->voli}/leger"), ['name' => 'PMR'])->assertOk();
        $this->send()->assertOk();
        $this->assertSame(['', '', '', 'A'], $this->row()['extras']);
    }

    public function test_terkunci_setelah_tenggat_cetak_dan_hak_akses(): void
    {
        $this->grade('A');
        $this->in(fn () => $this->setting('leger.deadline_print', '2026-12-10'));
        $this->send()->assertOk(); // hari terakhir masih boleh
        $this->grade('B');
        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00', 'Asia/Jakarta'));
        $this->send()->assertStatus(422);
        $this->assertSame('A', $this->row()['extras'][1]);
        // Tenggat semester lalu tidak mengunci semester Genap.
        $this->travelTo(CarbonImmutable::parse('2027-01-12 08:00', 'Asia/Jakarta'));
        $this->in(fn () => $this->setting('semester', 'Genap'));
        $this->grade('B');
        $this->send()->assertOk();

        $this->actingAs($this->s['student']->user)->postJson($this->api("ekskul/{$this->voli}/leger"))->assertForbidden();
        $this->in(fn () => Extracurricular::query()->update(['teacher_id' => null]));
        $this->send()->assertNotFound();
    }

    public function test_ketidakhadiran_dari_rekap_dan_koreksi_wali(): void
    {
        $sid = $this->s['student']->id;
        $this->assertNull($this->row()['absences_auto']); // belum ada catatan presensi sama sekali

        $this->in(function () use ($sid) {
            $old = Classroom::create(['name' => 'X-LAMA']);
            foreach (['2026-10-05' => ['S', $old->id], '2026-11-02' => ['S', null], '2026-11-03' => ['I', null], '2026-11-04' => ['A', null], '2026-11-05' => ['A', null], '2026-11-06' => ['H', null], '2026-06-01' => ['A', null]] as $d => [$st, $c]) {
                Attendance::create(['student_id' => $sid, 'classroom_id' => $c ?? $this->s['classroom']->id, 'date' => $d, 'status' => $st, 'method' => 'auto']);
            }
            $this->setting('holidays', [['id' => 'a', 'name' => 'Libur', 'kind' => 'sekolah', 'start' => '2026-11-05', 'end' => '2026-11-05', 'grades' => []]]);
        });
        $r = $this->row();
        $this->assertSame([2, 1, 1], $r['absences']); // kelas lama ikut, hari libur & tahun lalu tidak
        $this->guru()->getJson($this->sheetUrl())->assertJsonPath('attendance.since', '2026-10-05');
        $this->guru()->get($this->at($this->s['school'], 'rapor/'.$this->s['classroom']->id))->assertOk()->assertSee('2 hari');

        // Koreksi satu angka; dua lainnya tetap mengikuti rekap.
        $this->isi(['absences' => [null, null, 0]])->assertOk();
        $this->assertSame([2, 1, 0], $this->row()['absences']);
        $this->in(fn () => Attendance::create(['student_id' => $sid, 'classroom_id' => $this->s['classroom']->id, 'date' => '2026-11-09', 'status' => 'I', 'method' => 'auto']));
        $this->assertSame([2, 2, 0], $this->row()['absences']);
        $this->isi(['absences' => ['x', null, null]])->assertStatus(422);
        $this->isi(['absences' => ['', '', '']])->assertOk();
        $this->assertSame([2, 2, 1], $this->row()['absences']);
    }

    public function test_status_kiriman_dan_pengingat_untuk_wali(): void
    {
        $this->guru()->getJson($this->sheetUrl())->assertJsonPath('ekskul.0.column', 'BOLA VOLLY')->assertJsonPath('ekskul.0.members', 1)->assertJsonPath('ekskul.0.sent', 0)->assertJsonPath('extras_linked', [1]);
        $this->guru()->postJson($this->sheetUrl().'/ekskul/'.$this->voli.'/remind')->assertOk();
        $this->actingAs($this->s['student']->user)->postJson($this->sheetUrl().'/ekskul/'.$this->voli.'/remind')->assertForbidden();
    }
}
