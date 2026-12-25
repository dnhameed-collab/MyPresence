<?php

namespace Tests\Feature\Programs;

use App\Enums\Role;
use App\Models\Classroom;
use App\Models\LegerEntry;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Grades\LegerIntegration;
use Tests\TestCase;

/** Integrasi Daftar Nilai → Leger Rapor (Skema B): pemetaan mapel, kirim → terima/kembalikan, revisi, gabung per siswa. */
class LegerIntegrationTest extends TestCase
{
    private array $s;

    private Teacher $wali;

    private Teacher $guruK;

    private Student $budi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkint', 'level' => 'smk']);
        $this->tenant()->run($this->s['school'], function () {
            $mk = function (string $nik, string $name) {
                $u = User::factory()->create(['role' => Role::Teacher, 'username' => $nik]);
                $t = Teacher::create(['user_id' => $u->id, 'nik' => $nik, 'name' => $name]);
                $t->setRelation('user', $u);

                return $t;
            };
            $this->wali = $mk('77', 'Endang Wali');
            $this->guruK = $mk('78', 'Yohanes PAK');
            $c = $this->s['classroom'];
            $c->update(['homeroom_teacher_id' => $this->wali->id, 'grade' => 'X']);
            $su = User::factory()->create(['role' => Role::Student, 'username' => '1002']);
            $this->budi = Student::create(['user_id' => $su->id, 'nis' => '1002', 'name' => 'Budi Santoso', 'classroom_id' => $c->id]);
            $sch = fn ($t, $subj) => Schedule::create(['classroom_id' => $c->id, 'teacher_id' => $t->id, 'subject' => $subj, 'day' => 1, 'period_start' => 1, 'period_count' => 1]);
            $sch($this->s['teacher'], 'B. Jawa');
            $sch($this->s['teacher'], 'PAI');
            $sch($this->guruK, 'Pendidikan Agama Kristen');
            $sch($this->wali, 'Matematika');
            $sch($this->s['teacher'], 'Teknik Khusus');
            app(\App\Services\LegerService::class)->distribute($this->s['school'], $c->fresh());
        });
        $this->tenant()->forget();
    }

    private function api(string $p): string
    {
        return $this->at($this->s['school'], 'api/'.$p);
    }

    private function as(Teacher|User $who)
    {
        return $this->actingAs($who instanceof Teacher ? $who->user : $who);
    }

    private function book(Teacher $t, string $subject): int
    {
        return $this->as($t)->postJson($this->api('grade-books'), ['classroom_id' => $this->s['classroom']->id, 'subject' => $subject])->assertSuccessful()->json('id');
    }

    private function fill(Teacher $t, int $book, array $rows): void
    {
        $this->as($t)->putJson($this->api("grade-books/$book/entries"), ['rows' => array_map(fn ($sid, $v) => ['student_id' => $sid, 'lm' => [$v], 'sts_tes' => $v, 'sas_tes' => $v], array_keys($rows), $rows)])->assertOk();
    }

    private function sheet(): array
    {
        return $this->as($this->wali)->getJson($this->api('leger/classes/'.$this->s['classroom']->id))->assertOk()->json();
    }

    private function col(array $sheet, string $needle): int
    {
        foreach ($sheet['structure']['subjects'] as $j => $s) {
            if (str_contains(mb_strtolower($s['name']), $needle)) {
                return $j;
            }
        }
        $this->fail("kolom $needle tidak ada");
    }

    private function scoresOf(int $sid): array
    {
        return $this->tenant()->run($this->s['school'], fn () => (array) (LegerEntry::query()->where('student_id', $sid)->first()?->scores ?? []));
    }

    public function test_normalisasi_nama_mapel(): void
    {
        $i = app(LegerIntegration::class);
        $this->assertSame('bahasa jawa', $i->norm('B. Jawa'));
        $this->assertSame($i->norm('Pendidikan Jasmani, Olah Raga dan Kesehatan'), $i->norm('PJOK'));
        $this->assertSame('pendidikan agama', $i->norm('Pendidikan Agama Dan Budi Pekerti'));
        $this->assertSame($i->norm('Projek Kreatif dan Kewirausahaan'), $i->norm('PKK'));
        $this->assertSame('pendidikan pancasila', $i->norm('Pendidikan Pancasila dan Budi Pekerti'));
    }

    public function test_alur_kirim_terima_kembalikan_revisi_dan_gabung_per_siswa(): void
    {
        $guru = $this->s['teacher'];
        $aulia = $this->s['student']->id;
        $budi = $this->budi->id;

        // Pemetaan otomatis: B. Jawa → Bahasa Jawa, PAI & PAK → kolom agama; Teknik Khusus belum dipetakan.
        $m = collect($this->as($this->s['admin'])->getJson($this->api('leger/mapping?grade=X'))->assertOk()->json('subjects'))->keyBy('subject');
        $this->assertSame('otomatis', $m['B. Jawa']['how']);
        $this->assertSame('Bahasa Jawa', $m['B. Jawa']['column_name']);
        $this->assertStringContainsStringIgnoringCase('agama', $m['PAI']['column_name']);
        $this->assertSame($m['PAI']['column'], $m['Pendidikan Agama Kristen']['column']);
        $this->assertSame('belum', $m['Teknik Khusus']['how']);

        // Bahasa Jawa: belum semua siswa punya Nilai Rapor → tidak bisa dikirim.
        $bj = $this->book($guru, 'B. Jawa');
        $this->fill($guru, $bj, [$aulia => 80]);
        $info = $this->as($guru)->getJson($this->api("grade-books/$bj"))->assertOk()->json('leger');
        $this->assertSame('Bahasa Jawa', $info['column']);
        $this->assertFalse($info['can_send']);
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger"))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Budi Santoso'));

        $this->fill($guru, $bj, [$aulia => 80, $budi => 70]);
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger"))->assertOk()->assertJsonPath('leger.status', 'sent');
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger"))->assertStatus(422);
        // Selama menunggu wali kelas, isian Daftar Nilai dikunci (harus tarik kembali dulu).
        $this->as($guru)->putJson($this->api("grade-books/$bj/entries"), ['rows' => [['student_id' => $aulia, 'lm' => [10]]]])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Tarik kembali'));
        $this->as($guru)->putJson($this->api("grade-books/$bj"), ['lm_count' => 3])->assertStatus(422);

        // Leger: kolom terkunci, nilai tampil sebagai pratinjau, belum masuk skor.
        $L = $this->sheet();
        $j = $this->col($L, 'bahasa jawa');
        $this->assertTrue($L['can_review']);
        $this->assertEquals(80, $L['integration']['preview'][$aulia][$j]);
        $this->assertNull($L['rows'][0]['scores'][$j]);
        $colInfo = collect($L['integration']['columns'])->firstWhere('index', $j);
        $this->assertSame('sent', $colInfo['state']);
        $sub = $colInfo['items'][0]['submission_id'];

        // Wali mengetik di kolom tertaut → diabaikan.
        $scores = array_fill(0, count($L['structure']['subjects']), null);
        $scores[$j] = 99;
        $this->as($this->wali)->putJson($this->api("leger/classes/{$this->s['classroom']->id}/students/$aulia"), ['scores' => $scores])->assertOk();
        $this->assertNull($this->scoresOf($aulia)[$j] ?? null);

        // Guru lain tidak boleh menerima; wali mengembalikan dengan catatan (wajib).
        $this->as($this->guruK)->postJson($this->api("leger/submissions/$sub/accept"))->assertForbidden();
        $this->as($this->wali)->postJson($this->api("leger/submissions/$sub/return"))->assertStatus(422);
        $this->as($this->wali)->postJson($this->api("leger/submissions/$sub/return"), ['note' => 'Cek LM 1 Budi'])->assertOk();
        $this->assertSame('returned', $this->as($guru)->getJson($this->api("grade-books/$bj"))->json('leger.status'));
        $this->assertSame('Cek LM 1 Budi', $this->as($guru)->getJson($this->api("grade-books/$bj"))->json('leger.note'));

        // Kirim ulang → tarik kembali → kirim lagi → diterima → masuk leger.
        $this->fill($guru, $bj, [$aulia => 80, $budi => 75]);
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger"))->assertOk();
        $this->as($guru)->deleteJson($this->api("grade-books/$bj/leger"))->assertOk()->assertJsonPath('leger.status', 'draft');
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger"))->assertOk();
        $this->as($this->wali)->postJson($this->api('leger/classes/'.$this->s['classroom']->id.'/accept-all'))->assertOk()->assertJsonPath('message', fn ($m) => str_starts_with($m, '1 mapel'));
        $this->assertEquals(80, $this->scoresOf($aulia)[$j]);
        $this->assertEquals(75, $this->scoresOf($budi)[$j]);
        $this->as($guru)->deleteJson($this->api("grade-books/$bj/leger"))->assertStatus(422);
        $sub = collect($this->sheet()['integration']['columns'])->firstWhere('index', $j)['items'][0]['submission_id'];

        // Setelah diterima, perubahan Daftar Nilai tidak mengubah leger.
        $this->fill($guru, $bj, [$aulia => 60, $budi => 75]);
        $this->assertEquals(80, $this->scoresOf($aulia)[$j]);

        // Minta revisi → ditolak → nilai tetap; minta lagi → disetujui → kolom dikosongkan sampai dikirim ulang.
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger/revision"), ['reason' => 'Salah input'])->assertOk()->assertJsonPath('leger.status', 'revision');
        $this->as($this->wali)->postJson($this->api("leger/submissions/$sub/reject-revision"), ['note' => 'Sudah benar'])->assertOk();
        $this->assertEquals(80, $this->scoresOf($aulia)[$j]);
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger/revision"), ['reason' => 'Salah input LM'])->assertOk();
        $this->as($this->wali)->postJson($this->api("leger/submissions/$sub/approve-revision"))->assertOk();
        $this->assertNull($this->scoresOf($aulia)[$j]);
        $this->as($guru)->postJson($this->api("grade-books/$bj/leger"))->assertOk();
        $this->as($this->wali)->postJson($this->api("leger/submissions/$sub/accept"))->assertOk();
        $this->assertEquals(60, $this->scoresOf($aulia)[$j]);

        // Agama: PAI (Aulia saja) + PAK (Budi saja) → satu kolom, gabung per siswa; kirim sebagian boleh karena kolom gabungan.
        $pai = $this->book($guru, 'PAI');
        $this->fill($guru, $pai, [$aulia => 88]);
        $this->as($guru)->postJson($this->api("grade-books/$pai/leger"))->assertOk();
        $pak = $this->book($this->guruK, 'Pendidikan Agama Kristen');
        $this->fill($this->guruK, $pak, [$budi => 91]);
        $this->as($this->guruK)->postJson($this->api("grade-books/$pak/leger"))->assertOk();
        $this->as($this->wali)->postJson($this->api('leger/classes/'.$this->s['classroom']->id.'/accept-all'))->assertOk();
        $ja = $this->col($L, 'agama');
        $this->assertEquals(88, $this->scoresOf($aulia)[$ja]);
        $this->assertEquals(91, $this->scoresOf($budi)[$ja]);

        // Wali kelas yang juga pengampu: langsung diterima.
        $mtk = $this->book($this->wali, 'Matematika');
        $this->fill($this->wali, $mtk, [$aulia => 90, $budi => 85]);
        $this->as($this->wali)->postJson($this->api("grade-books/$mtk/leger"))->assertOk()->assertJsonPath('leger.status', 'accepted');
        $this->assertEquals(90, $this->scoresOf($aulia)[$this->col($L, 'matematika')]);

        // Mapel belum dipetakan → ditolak; admin memetakan → bisa dikirim.
        $tk = $this->book($guru, 'Teknik Khusus');
        $this->fill($guru, $tk, [$aulia => 77, $budi => 78]);
        $this->as($guru)->postJson($this->api("grade-books/$tk/leger"))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'belum dipetakan'));
        $this->as($this->s['admin'])->putJson($this->api('leger/mapping'), ['grade' => 'X', 'map' => ['Teknik Khusus' => 'Kolom Fiktif']])->assertStatus(422);
        $this->as($this->s['admin'])->putJson($this->api('leger/mapping'), ['grade' => 'X', 'map' => ['Teknik Khusus' => 'Mata Pelajaran Konsentrasi Keahlian']])->assertOk()
            ->assertJsonPath('summary.manual', 1);
        $this->as($guru)->postJson($this->api("grade-books/$tk/leger"))->assertOk()->assertJsonPath('leger.status', 'sent');

        // Pantau admin & pengingat.
        $mon = $this->as($this->s['admin'])->getJson($this->api('leger/monitor?grade=X'))->assertOk()->json();
        $row = $mon['classes'][0];
        $this->assertSame('accepted', $row['cells'][$j]['state']);
        $this->assertSame('sent', $row['cells'][$this->col($L, 'konsentrasi')]['state']);
        $this->assertSame('manual', $row['cells'][$this->col($L, 'sejarah')]['state']);
        $this->as($this->s['admin'])->postJson($this->api('leger/remind'), ['grade' => 'X'])->assertOk();

        // Tenggat tersimpan di pengaturan leger.
        $this->as($this->s['admin'])->putJson($this->api('leger/settings'), ['semester' => 'Gasal', 'deadline_send' => '2026-12-19', 'deadline_print' => '2026-12-22'])->assertOk();
        $this->assertSame('2026-12-19', $this->as($guru)->getJson($this->api("grade-books/$tk"))->json('leger.deadline'));
        $this->as($this->s['admin'])->putJson($this->api('leger/settings'), ['semester' => 'Gasal', 'deadline_send' => '2026-12-22', 'deadline_print' => '2026-12-19'])->assertStatus(422);
    }
}
