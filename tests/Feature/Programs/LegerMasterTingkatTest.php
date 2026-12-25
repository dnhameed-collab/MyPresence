<?php

namespace Tests\Feature\Programs;

use App\Enums\Role;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/** Master rapor per tingkat (MASTER RAPOR KELAS X / XI / XII) → wali kelas memakai master tingkat kelasnya. */
class LegerMasterTingkatTest extends TestCase
{
    private array $s;

    private Classroom $xii;

    private Teacher $waliXii;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkcb', 'name' => 'SMK Contoh', 'address' => 'Jl. Merdeka 1']);
        $this->tenant()->run($this->s['school'], function () {
            // X-FKK 1 (tingkat X) diwalikan guru bawaan; XII LPKC 2 diwalikan guru lain.
            $this->s['classroom']->update(['homeroom_teacher_id' => $this->s['teacher']->id]);
            $u = User::factory()->create(['role' => Role::Teacher, 'username' => '88']);
            $this->waliXii = Teacher::create(['user_id' => $u->id, 'nik' => '88', 'name' => 'Nur Wali XII']);
            $this->waliXii->setRelation('user', $u);
            $this->xii = Classroom::create(['name' => 'XII LPKC 2', 'homeroom_teacher_id' => $this->waliXii->id]);
            $su = User::factory()->create(['role' => Role::Student, 'username' => '2001']);
            Student::create(['user_id' => $su->id, 'nis' => '2001', 'name' => 'Dewi', 'classroom_id' => $this->xii->id]);
        });
        $this->tenant()->forget();
    }

    private function api(string $p): string
    {
        return $this->at($this->s['school'], 'api/'.$p);
    }

    private function admin()
    {
        return $this->actingAs($this->s['admin']);
    }

    private function upload(string $path, string $name, ?string $grade)
    {
        return $this->admin()->post($this->api('leger/master'), array_filter(['file' => new UploadedFile($path, $name, null, null, true), 'grade' => $grade]), ['Accept' => 'application/json']);
    }

    /** Tiruan MASTER RAPOR KELAS X: leger · Kokurikuler · Capaian Materi · RAPOR. */
    private function masterX(array $order = ['Pendidikan Pancasila', 'Seni Budaya', 'Matematika', 'Bahasa Jawa']): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mx').'.xlsx';
        $w = new Writer;
        $w->openToFile($tmp);
        $w->getCurrentSheet()->setName('leger');
        $w->addRow(Row::fromValues(['NO', 'NISN', 'Nama Murid', ...$order, 'JUMLAH', 'PERINGKAT', 'Pramuka', 'OSIS', 'PMR', 'Izin', 'Sakit', 'Tanpa Keterangan']));
        $w->addRow(Row::fromValues([1, '', '', '', '', '', '', '', '', '-', '-', '-', 0, 0, 0]));
        $w->addNewSheetAndMakeItCurrent()->setName('Kokurikuler');
        $w->addRow(Row::fromValues(['NO', 'NISN', 'Nama Murid', 'Kokurikuler', 'Catatan Wali Kelas']));
        $w->addNewSheetAndMakeItCurrent()->setName('Capaian Materi');
        $w->addRow(Row::fromValues(['NO', 'Mata Pelajaran', 'Capaian Materi', 'Capaian Materi (Perlu Peningkatan)']));
        $w->addRow(Row::fromValues([1, 'Pendidikan Pancasila', 'nilai-nilai Pancasila', '']));
        $w->addRow(Row::fromValues([2, 'Matematika', 'aljabar dan fungsi', 'namun perlu peningkatan pada peluang']));
        $w->addRow(Row::fromValues([3, 'Bahasa Jawa', 'aksara Jawa', '']));
        $w->addRow(Row::fromValues([4, 'Seni Budaya', '', '']));
        $w->addNewSheetAndMakeItCurrent()->setName('RAPOR');
        $w->addRow(Row::fromValues(['Nama Murid', '', '', ':']));
        $w->addRow(Row::fromValues(['LAPORAN HASIL BELAJAR']));
        $w->addRow(Row::fromValues(['No', 'Mata Pelajaran', '', 'Nilai Akhir', '', 'Capaian Kompetensi']));
        $w->addRow(Row::fromValues(['Mata Pelajaran Umum']));
        $w->addRow(Row::fromValues([1, $order[0]]));
        $w->addRow(Row::fromValues([2, $order[1]]));
        $w->addRow(Row::fromValues(['Mata Pelajaran Kejuruan']));
        $w->addRow(Row::fromValues([1, $order[2]]));
        $w->addRow(Row::fromValues(['No', 'Mata Pelajaran', '', 'Nilai Akhir']));
        $w->addRow(Row::fromValues(['Muatan Lokal']));
        $w->addRow(Row::fromValues([1, $order[3]]));
        $w->addRow(Row::fromValues(['Kokurikuler']));
        $w->addRow(Row::fromValues(['No.', 'Ekstrakurikuler', '', 'Keterangan']));
        $w->addRow(Row::fromValues([1, 'Pramuka']));
        $w->close();

        return $tmp;
    }

    /** Tiruan MASTER RAPOR KELAS XII: DATA · NILAI (baris judul dulu) · CAPAIAN MATERI (kolom tidak sejajar) · KOKURIKULER · RAPORT. */
    private function masterXii(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mxii').'.xlsx';
        $w = new Writer;
        $w->openToFile($tmp);
        $w->getCurrentSheet()->setName('DATA');
        $w->addRow(Row::fromValues(['Sekolah', 'SMK Contoh']));
        $w->addNewSheetAndMakeItCurrent()->setName('NILAI');
        $w->addRow(Row::fromValues(['KELAS XII LPKC 2']));
        $w->addRow(Row::fromValues(['', 'NAMA', 'NISN', 'Pendidikan Pancasila', 'Bahasa Jawa', 'Matematika', 'LP Keperawatan dan Caregiving', 'rata rata', 'jumlah', 'ranking', 'EKTRAKULIKULER', 'Musik', 'PRAMUKA', 'KEHADIRAN', 'Sakit']));
        $w->addNewSheetAndMakeItCurrent()->setName('CAPAIAN MATERI');
        $w->addRow(Row::fromValues(['', 'NAMA', 'NISN', 'Pendidikan Pancasila', '', 'Sejarah', '', 'Bahasa Jawa', '', 'Matematika', '', 'LP Keperawatan dan Caregiving', '']));
        $w->addRow(Row::fromValues(['', '', '', 'SANGAT DIPAHAMI', 'BELUM DIPAHAMI', 'SANGAT DIPAHAMI', 'BELUM DIPAHAMI', 'SANGAT DIPAHAMI', 'BELUM DIPAHAMI', 'SANGAT DIPAHAMI', 'BELUM DIPAHAMI', 'SANGAT DIPAHAMI', 'BELUM DIPAHAMI']));
        $w->addRow(Row::fromValues([1, '', '', 'demokrasi', 'hak asasi', '-', '-', 'tembang', 'aksara', 'statistika', 'peluang', 'caregiving', 'triase']));
        $w->addNewSheetAndMakeItCurrent()->setName('KOKURIKULER');
        $w->addRow(Row::fromValues(['NO', 'NISN', 'NAMA', 'KOKURIKULER']));
        $w->addNewSheetAndMakeItCurrent()->setName('RAPORT');
        $w->addRow(Row::fromValues(['', 'LAPORAN HASIL BELAJAR']));
        $w->addRow(Row::fromValues(['', 'A. KELOMPOK MATA PELAJARAN UMUM']));
        $w->addRow(Row::fromValues(['', 1, 'Pendidikan Pancasila']));
        $w->addRow(Row::fromValues(['', 'B. KELOMPOK MATA PELAJARAN KEJURUAN']));
        $w->addRow(Row::fromValues(['', 2, 'Matematika']));
        $w->addRow(Row::fromValues(['', 3, 'LP Keperawatan dan Caregiving']));
        $w->addRow(Row::fromValues(['', 'C. MUATAN LOKAL']));
        $w->addRow(Row::fromValues(['', 4, 'Bahasa Jawa']));
        $w->close();

        return $tmp;
    }

    public function test_master_per_tingkat_dipakai_wali_kelas_tingkat_itu(): void
    {
        $this->upload($this->masterX(), 'MASTER RAPOR KELAS X.xlsx', 'X')->assertOk()
            ->assertJsonPath('message', 'Master rapor tingkat X diganti: 4 mapel, 3 ekstrakurikuler.');
        $this->upload($this->masterXii(), 'MASTER RAPOR KELAS XII.xlsx', 'XII')->assertOk()
            ->assertJsonPath('message', 'Master rapor tingkat XII diganti: 4 mapel, 2 ekstrakurikuler.');
        $this->upload($this->masterX(), 'x.xlsx', 'IX')->assertStatus(422);

        $grades = collect($this->admin()->getJson($this->api('leger'))->assertOk()->json('grades'))->keyBy('grade');
        $this->assertSame(['X', 'XI', 'XII'], $grades->keys()->all());
        $this->assertSame('predikat', $grades['X']['mode']);
        $this->assertSame('MASTER RAPOR KELAS X.xlsx', $grades['X']['master_name']);
        $this->assertSame(['Mata Pelajaran Umum', 'Mata Pelajaran Umum', 'Mata Pelajaran Kejuruan', 'Muatan Lokal'], array_column($grades['X']['subjects'], 'group'));
        $this->assertSame(['Pramuka', 'OSIS', 'PMR'], $grades['X']['extracurriculars']);
        $this->assertSame('namun perlu peningkatan pada peluang', $grades['X']['subjects'][2]['needs']);
        $this->assertFalse($grades['XI']['own']); // XI belum diunggah → master umum/bawaan
        // XII: urutan & kelompok mengikuti RAPORT; capaian dicocokkan menurut nama kolom (bukan posisi).
        $this->assertSame('per_siswa', $grades['XII']['mode']);
        $this->assertSame(['Pendidikan Pancasila', 'Matematika', 'LP Keperawatan dan Caregiving', 'Bahasa Jawa'], array_column($grades['XII']['subjects'], 'name'));
        $this->assertSame(['Mata Pelajaran Umum', 'Mata Pelajaran Kejuruan', 'Mata Pelajaran Kejuruan', 'Muatan Lokal'], array_column($grades['XII']['subjects'], 'group'));
        $this->assertSame(['statistika', 'peluang'], [$grades['XII']['subjects'][1]['mastered'], $grades['XII']['subjects'][1]['needs']]);
        $this->assertSame(['Musik', 'PRAMUKA'], $grades['XII']['extracurriculars']);

        // Distribusi hanya tingkat X.
        $this->admin()->postJson($this->api('leger/distribute'), ['grade' => 'X'])->assertOk()->assertJsonPath('message', 'Leger tingkat X didistribusikan ke 1 wali kelas.');
        $this->actingAs($this->waliXii->user)->getJson($this->api('leger/classes/'.$this->xii->id))->assertForbidden();
        $this->admin()->postJson($this->api('leger/distribute'), ['grade' => 'XII'])->assertOk();

        // Wali X: struktur tingkat X, capaian dari predikat nilai.
        $kelasX = 'leger/classes/'.$this->s['classroom']->id;
        $wali = fn () => $this->actingAs($this->s['teacher']->user);
        $wali()->getJson($this->api($kelasX))->assertOk()->assertJsonPath('structure.grade', 'X')->assertJsonPath('classroom.phase', 'E');
        $wali()->putJson($this->api($kelasX.'/students/'.$this->s['student']->id), ['scores' => [85, null, 92, 65], 'extras' => ['A', '', 'B'],
            'co_curricular' => 'Baik', 'note' => 'Pertahankan semangat belajar.'])->assertOk();
        $r = $wali()->getJson($this->api($kelasX))->json('rows.0');
        $this->assertSame(['Mencapai kompetensi dengan sangat baik dalam hal aljabar dan fungsi namun perlu peningkatan pada peluang'], $r['descriptions'][2]);
        $this->assertSame(['Mencapai kompetensi dengan baik dalam hal nilai-nilai Pancasila'], $r['descriptions'][0]);
        $this->assertSame(['Belum mencapai kompetensi dalam hal aksara Jawa'], $r['descriptions'][3]);
        $this->assertSame([], $r['descriptions'][1]); // nilai kosong
        $this->assertSame([['name' => 'Pramuka', 'text' => 'Melaksanakan Pramuka dengan sangat baik'], ['name' => 'PMR', 'text' => 'Melaksanakan PMR dengan baik']], $r['extras_text']);
        $this->assertStringContainsString('kegiatan kokurikuler dengan predikat Baik', $r['co_text']);

        // Wali XII: struktur tingkat XII, kalimat per siswa.
        $rx = $this->actingAs($this->waliXii->user)->getJson($this->api('leger/classes/'.$this->xii->id))->assertOk()->assertJsonPath('structure.grade', 'XII')->json('rows.0');
        $this->assertSame(['Dewi menunjukkan pemahaman dalam statistika', 'Dewi membutuhkan bimbingan dalam peluang'], $rx['descriptions'][1]);

        // Rapor cetak memakai kelompok master tingkat, kokurikuler, catatan wali.
        $this->admin()->putJson($this->api('leger/settings'), ['semester' => 'Gasal', 'principal_name' => 'Kepala Contoh', 'city' => 'Kab. Banyumas', 'report_date' => '15 Desember 2026'])->assertOk();
        $wali()->get($this->at($this->s['school'], 'rapor/'.$this->s['classroom']->id))->assertOk()
            ->assertSee('C. MUATAN LOKAL')->assertSee('Melaksanakan Pramuka dengan sangat baik')->assertSee('Pertahankan semangat belajar.')
            ->assertSee('kegiatan kokurikuler dengan predikat Baik')->assertSee('Kab. Banyumas, 15 Desember 2026')->assertDontSee('B. MATA PELAJARAN UMUM');
    }

    public function test_ganti_master_tingkat_memetakan_ulang_nilai_menurut_nama_mapel(): void
    {
        $this->upload($this->masterX(), 'MASTER RAPOR KELAS X.xlsx', 'X')->assertOk();
        $this->admin()->postJson($this->api('leger/distribute'))->assertOk();
        $kelasX = 'leger/classes/'.$this->s['classroom']->id;
        $wali = fn () => $this->actingAs($this->s['teacher']->user);
        // Urutan: Pancasila, Seni Budaya, Matematika, Bahasa Jawa
        $wali()->putJson($this->api($kelasX.'/students/'.$this->s['student']->id), ['scores' => [81, 82, 83, 84], 'extras' => ['A', 'B', 'C']])->assertOk();

        // Master baru: urutan mapel berubah → nilai ikut nama mapel.
        $this->upload($this->masterX(['Matematika', 'Bahasa Jawa', 'Pendidikan Pancasila', 'Seni Budaya']), 'X v2.xlsx', 'X')->assertOk();
        $r = $wali()->getJson($this->api($kelasX))->json();
        $this->assertSame(['Matematika', 'Bahasa Jawa', 'Pendidikan Pancasila', 'Seni Budaya'], array_column($r['structure']['subjects'], 'name'));
        $this->assertEquals([83, 84, 81, 82], $r['rows'][0]['scores']);
        $this->assertSame(['A', 'B', 'C'], $r['rows'][0]['extras']);

        // Hapus master tingkat → kembali ke master umum (bawaan); tingkat lain tidak terpengaruh.
        $this->admin()->deleteJson($this->api('leger/master?grade=X'))->assertOk();
        $this->assertSame(11, count($wali()->getJson($this->api($kelasX))->json('structure.subjects')));
        $this->actingAs($this->waliXii->user)->deleteJson($this->api('leger/master?grade=X'))->assertForbidden();
    }
}
