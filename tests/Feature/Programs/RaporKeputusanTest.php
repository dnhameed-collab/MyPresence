<?php

namespace Tests\Feature\Programs;

use App\Models\Classroom;
use Tests\TestCase;

/** Rapor: tanda tangan Orang Tua kiri, Wali Kelas kanan, Kepala Sekolah tengah; semester genap + kotak Keputusan naik/tinggal kelas. */
class RaporKeputusanTest extends TestCase
{
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkrk', 'name' => 'SMK Contoh', 'address' => 'Jl. Merdeka 1']);
        $this->tenant()->run($this->s['school'], fn () => $this->s['classroom']->update(['homeroom_teacher_id' => $this->s['teacher']->id, 'grade' => 'X']));
        $this->tenant()->forget();
    }

    private function api(string $p): string
    {
        return $this->at($this->s['school'], 'api/'.$p);
    }

    private function rapor()
    {
        return $this->actingAs($this->s['teacher']->user)->get($this->at($this->s['school'], 'rapor/'.$this->s['classroom']->id));
    }

    private function periode(string $sem): void
    {
        $this->actingAs($this->s['admin'])->putJson($this->api('leger/settings'), ['semester' => $sem, 'year' => '2026/2027', 'principal_name' => 'Ramadhani Putri Prihatin, S.Pd., Gr.', 'city' => 'Kab. Banyumas'])->assertOk();
        $this->actingAs($this->s['admin'])->postJson($this->api('leger/distribute'))->assertOk();
    }

    public function test_gasal_tanpa_kotak_keputusan_tanda_tangan_baru(): void
    {
        $this->periode('Gasal');
        $this->actingAs($this->s['teacher']->user)->getJson($this->api('leger/classes/'.$this->s['classroom']->id))->assertOk()->assertJsonPath('promotion', null);
        $this->rapor()->assertOk()->assertDontSee('Keputusan')->assertSeeInOrder(['Orang Tua/ Wali', 'Kab. Banyumas', 'Wali Kelas', 'NIK.', 'Mengetahui,', 'Kepala Sekolah', 'Ramadhani Putri Prihatin, S.Pd., Gr.', 'NIP. -'], false);
    }

    public function test_genap_keputusan_naik_bawaan_dan_tinggal_dicoret(): void
    {
        $this->periode('Genap');
        $kelas = 'leger/classes/'.$this->s['classroom']->id;
        $wali = $this->actingAs($this->s['teacher']->user);
        $wali->getJson($this->api($kelas))->assertOk()->assertJsonPath('promotion', ['from' => 'X', 'to' => 'XI', 'final' => false])->assertJsonPath('rows.0.promotion', 'naik');
        $this->rapor()->assertOk()->assertSeeInOrder(['Keputusan', 'Berdasarkan hasil yang dicapai Semester 1 dan 2', 'Naik ke Kelas XI /', '<s>Tinggal di Kelas X</s>', 'Orang Tua/ Wali', 'Wali Kelas', 'Kepala Sekolah'], false);

        $sid = $this->s['student']->id;
        $wali->putJson($this->api($kelas.'/students/'.$sid), ['promotion' => 'lulus'])->assertStatus(422);
        $wali->putJson($this->api($kelas.'/students/'.$sid), ['promotion' => 'tinggal'])->assertOk();
        $wali->getJson($this->api($kelas))->assertJsonPath('rows.0.promotion', 'tinggal');
        $this->rapor()->assertOk()->assertSee('<s>Naik ke Kelas XI</s> / Tinggal di Kelas X', false);
    }

    public function test_genap_tingkat_akhir_lulus_tidak_lulus(): void
    {
        $this->tenant()->run($this->s['school'], fn () => Classroom::query()->whereKey($this->s['classroom']->id)->update(['grade' => 'XII']));
        $this->tenant()->forget();
        $this->periode('Genap');
        $kelas = 'leger/classes/'.$this->s['classroom']->id;
        $this->actingAs($this->s['teacher']->user)->getJson($this->api($kelas))->assertJsonPath('promotion', ['from' => 'XII', 'to' => null, 'final' => true]);
        $this->rapor()->assertOk()->assertSeeInOrder(['Keputusan', 'Lulus /', '<s>Tidak Lulus</s>', 'Kepala Sekolah'], false);
        $this->actingAs($this->s['teacher']->user)->putJson($this->api($kelas.'/students/'.$this->s['student']->id), ['promotion' => 'tinggal'])->assertOk();
        $this->rapor()->assertOk()->assertSee('<s>Lulus</s> / Tidak Lulus', false);
    }

    public function test_kokurikuler_angka_deskripsi_otomatis_di_gasal(): void
    {
        $this->periode('Gasal');
        $kelas = 'leger/classes/'.$this->s['classroom']->id;
        $wali = $this->actingAs($this->s['teacher']->user);
        $this->rapor()->assertOk()->assertSee('Kokurikuler'); // selalu tampil, walau belum diisi
        $put = fn ($v) => $wali->putJson($this->api($kelas.'/students/'.$this->s['student']->id), ['co_curricular' => $v]);
        $put('abc')->assertStatus(422);
        $put('101')->assertStatus(422);
        $put('92,5')->assertOk();
        $r = $wali->getJson($this->api($kelas))->json('rows.0');
        $this->assertSame(92.5, $r['co_score']);
        $this->assertSame('Sangat Baik', $r['co_predicate']);
        $this->assertStringContainsString('menunjukkan capaian yang sangat baik dalam penguatan profil lulusan', $r['co_text']);
        $this->rapor()->assertOk()->assertSee('dengan predikat Sangat Baik.')->assertSee('92,5');
        $put(65)->assertOk();
        $this->assertSame('Perlu Bimbingan', $wali->getJson($this->api($kelas))->json('rows.0.co_predicate'));
    }
}
