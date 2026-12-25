<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** Rekap absensi bulanan / semester per kelas + unduh Excel & PDF. */
class AttendanceRecapTest extends TestCase
{
    private array $s;

    private Classroom $other;

    private Student $moved;

    protected function setUp(): void
    {
        parent::setUp();
        // Jumat, 20 November 2026 (WIB): hari efektif November = 2–6, 9–13, 16–20 → 15 hari sekolah.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Jakarta'));
        $this->s = $this->makeSchool(['subdomain' => 'smkn1']);

        $this->tenant()->run($this->s['school'], function () {
            $c = $this->s['classroom'];
            $sid = $this->s['student']->id;
            $rec = fn (int $student, ?int $class, string $date, string $st, bool $late = false) => Attendance::create([
                'student_id' => $student, 'classroom_id' => $class, 'date' => $date, 'status' => $st, 'method' => $st === 'A' ? 'auto' : 'qr', 'is_late' => $late,
            ]);
            // Siswa utama: 4 hadir (1 terlambat), 1 sakit, 1 izin, 2 alpa di bulan November; 1 hadir di Oktober (bukan periode).
            foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $d) {
                $rec($sid, $c->id, $d, 'H');
            }
            $rec($sid, $c->id, '2026-11-05', 'H', true);
            $rec($sid, $c->id, '2026-11-06', 'S');
            $rec($sid, $c->id, '2026-11-09', 'I');
            $rec($sid, $c->id, '2026-11-10', 'A');
            $rec($sid, $c->id, '2026-11-11', 'A');
            $rec($sid, $c->id, '2026-10-30', 'H');

            // Siswa pindah: 2 hadir di kelas ini, lalu pindah ke kelas lain (catatan di kelas baru tidak ikut).
            $this->other = Classroom::create(['name' => 'X-FKK 2']);
            $u = User::factory()->create(['role' => 'student', 'username' => '1002']);
            $this->moved = Student::create(['user_id' => $u->id, 'nis' => '1002', 'name' => 'Bima Pratama', 'classroom_id' => $c->id]);
            $rec($this->moved->id, $c->id, '2026-11-02', 'H');
            $rec($this->moved->id, $c->id, '2026-11-03', 'H');
            $this->moved->update(['classroom_id' => $this->other->id]);
            $rec($this->moved->id, $this->other->id, '2026-11-04', 'H');
        });
        $this->tenant()->forget();
    }

    private function api(string $q = ''): string
    {
        return $this->at($this->s['school'], 'api/classrooms/'.$this->s['classroom']->id.'/attendance-recap'.$q);
    }

    private function homeroom(): void
    {
        $this->tenant()->run($this->s['school'], fn () => $this->s['classroom']->update(['homeroom_teacher_id' => $this->s['teacher']->id]));
        $this->tenant()->forget();
    }

    public function test_rekap_bulanan_menghitung_hari_efektif_status_terlambat_dan_persen(): void
    {
        $r = $this->actingAs($this->s['admin'])->getJson($this->api('?bulan=2026-11'))->assertOk()->json();

        $this->assertSame('November 2026', $r['period']['label']);
        $this->assertSame(15, $r['effective_days']);
        $this->assertCount(30, $r['dates']);
        $this->assertFalse(collect($r['dates'])->firstWhere('date', '2026-11-07')['school_day'], 'Sabtu bukan hari sekolah');

        $main = collect($r['rows'])->firstWhere('student.nis', '1001');
        $this->assertSame([4, 1, 1, 2, 1], [$main['H'], $main['S'], $main['I'], $main['A'], $main['late']]);
        $this->assertEquals(26.7, $main['percent']); // 4 / 15 hari efektif
        $this->assertSame('HT', $main['days']['2026-11-05']);
        $this->assertArrayNotHasKey('2026-10-30', $main['days'], 'Oktober di luar periode');
        $this->assertSame('', $main['note']);

        // Pindah kelas: hanya catatan saat masih di kelas ini.
        $moved = collect($r['rows'])->firstWhere('student.nis', '1002');
        $this->assertSame(2, $moved['H']);
        $this->assertSame('Pindah kelas', $moved['note']);

        $this->assertSame(['H' => 6, 'S' => 1, 'I' => 1, 'A' => 2, 'late' => 1], $r['totals']);
        $this->assertCount(12, $r['months']);
        $this->assertSame('ganjil', $r['current_semester']);
    }

    public function test_rekap_semester_tanpa_kisi_harian(): void
    {
        $r = $this->actingAs($this->s['admin'])->getJson($this->api('?semester=ganjil&tahun=2026/2027'))->assertOk()->json();
        $this->assertSame('semester', $r['period']['kind']);
        $this->assertSame(['2026-07-01', '2026-12-31'], [$r['period']['from'], $r['period']['to']]);
        $this->assertSame([], $r['dates']);
        $main = collect($r['rows'])->firstWhere('student.nis', '1001');
        $this->assertSame(5, $main['H'], 'Oktober ikut dihitung dalam semester ganjil');
        // Hari efektif dihitung sejak catatan pertama kelas (Jumat 30 Okt) s.d. hari ini (20 Nov): 1 + 15 hari.
        // Juli–Oktober tanpa catatan (sekolah belum memakai aplikasi) tidak menurunkan persentase.
        $this->assertSame(['2026-10-30', '2026-11-20'], [$r['counted_from'], $r['counted_until']]);
        $this->assertSame(16, $r['effective_days']);
        $this->assertEquals(31.3, $main['percent']); // 5 / 16

        $genap = $this->actingAs($this->s['admin'])->getJson($this->api('?semester=genap&tahun=2026/2027'))->assertOk()->json();
        $this->assertSame(['2027-01-01', '2027-06-30'], [$genap['period']['from'], $genap['period']['to']]);
        $this->assertSame(0, $genap['effective_days'], 'semester yang belum berjalan: 0 hari efektif');
        $this->assertNull(collect($genap['rows'])->firstWhere('student.nis', '1001')['percent']);
    }

    public function test_input_periode_tidak_valid_ditolak(): void
    {
        $this->actingAs($this->s['admin'])->getJson($this->api('?bulan=2026-13'))->assertUnprocessable();
        $this->actingAs($this->s['admin'])->getJson($this->api('?semester=tengah'))->assertUnprocessable();
        $this->actingAs($this->s['admin'])->getJson($this->api('?semester=ganjil&tahun=2026/2030'))->assertUnprocessable();
        $this->actingAs($this->s['admin'])->getJson($this->api('/export?format=docx'))->assertUnprocessable();
    }

    public function test_hak_akses_admin_wali_kelas_dan_guru_pengampu_saja(): void
    {
        // Guru yang tidak mengajar & bukan wali kelas: ditolak.
        $this->actingAs($this->s['teacher']->user)->getJson($this->api())->assertForbidden();
        $this->homeroom();
        $this->actingAs($this->s['teacher']->user)->getJson($this->api())->assertOk();
        // Siswa tidak bisa membuka rekap kelas.
        $this->actingAs($this->s['student']->user)->getJson($this->api())->assertForbidden();

        // Sekolah lain: kelas tidak terlihat sama sekali.
        $b = $this->makeSchool(['subdomain' => 'smkn2']);
        $this->tenant()->forget();
        $this->actingAs($b['admin'])->withSession(['tenant_id' => $b['school']->id])
            ->getJson($this->at($b['school'], 'api/classrooms/'.$this->s['classroom']->id.'/attendance-recap'))->assertNotFound();
    }

    public function test_unduh_excel_berisi_rekap(): void
    {
        $this->homeroom();
        $res = $this->actingAs($this->s['teacher']->user)->get($this->api('/export?format=xlsx&bulan=2026-11'))->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('Rekap Absensi X-FKK 1 - November 2026.xlsx', $res->headers->get('Content-Disposition'));

        $file = $res->baseResponse->getFile()->getPathname();
        $copy = tempnam(sys_get_temp_dir(), 'rk').'.xlsx';
        copy($file, $copy);
        $rows = [];
        $reader = new Reader;
        $reader->open($copy);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(fn ($c) => $c instanceof \DateTimeInterface ? $c->format('Y-m-d') : $c, $row->toArray());
            }
        }
        $reader->close();
        @unlink($copy);

        $this->assertSame('REKAP ABSENSI SISWA', $rows[0][0]);
        $head = collect($rows)->first(fn ($r) => ($r[0] ?? null) === 'No');
        $this->assertSame(['No', 'NIS', 'Nama', '1'], array_slice($head, 0, 4));
        $this->assertContains('% Hadir', $head);
        $main = collect($rows)->first(fn ($r) => ($r[2] ?? null) === 'Aulia Rahma');
        $hadir = array_search('Hadir', $head, true);
        $this->assertEquals([4, 1, 1, 2, 1], array_slice($main, $hadir, 5));
        $this->assertSame('HT', $main[3 + 4], 'tanggal 5 = hadir terlambat'); // kolom tanggal 5
        $this->assertSame('-', $main[3 + 6], 'tanggal 7 (Sabtu) = bukan hari sekolah');
    }

    public function test_portal_kelas_menampilkan_tautan_unduh_rekap_per_periode(): void
    {
        $id = $this->s['classroom']->id;
        $page = $this->actingAs($this->s['admin'])->withSession(['tenant_id' => $this->s['school']->id])
            ->get($this->at($this->s['school'], 'kelas'))->assertOk();
        $page->assertSee('Rekap November 2026');
        $page->assertSee("/api/classrooms/{$id}/attendance-recap/export?format=xlsx&amp;bulan=2026-11", false);

        $sem = $this->actingAs($this->s['admin'])->get($this->at($this->s['school'], 'kelas?rekap='.rawurlencode('semester=ganjil&tahun=2026%2F2027')))->assertOk();
        $sem->assertSee('Rekap Semester Ganjil 2026/2027');
        $sem->assertSee('export?format=pdf&amp;semester=ganjil&amp;tahun=2026%2F2027', false);
        // Semester genap tahun berjalan belum dimulai (November) → tidak ditawarkan.
        $sem->assertDontSee('Semester Genap 2026/2027');

        // Nilai di luar daftar pilihan tidak pernah masuk ke tautan.
        $bad = $this->actingAs($this->s['admin'])->get($this->at($this->s['school'], 'kelas?rekap='.rawurlencode('bulan=2026-11&x="><script>')))->assertOk();
        $bad->assertDontSee('<script>', false);
        $bad->assertSee('Rekap November 2026');
    }

    public function test_unduh_pdf_bulanan_dan_semester(): void
    {
        $res = $this->actingAs($this->s['admin'])->get($this->api('/export?format=pdf&bulan=2026-11'))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $res->getContent());
        $this->assertStringContainsString('Rekap Absensi X-FKK 1 - November 2026.pdf', $res->headers->get('Content-Disposition'));

        $sem = $this->actingAs($this->s['admin'])->get($this->api('/export?format=pdf&semester=ganjil&tahun=2026/2027'))->assertOk();
        $this->assertStringStartsWith('%PDF-', $sem->getContent());
        $this->assertStringContainsString('Semester Ganjil 2026-2027', urldecode($sem->headers->get('Content-Disposition')));
    }
}
