<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Schedule;
use App\Models\Student;
use App\Services\Grades\AssignmentGradeSync;
use Tests\TestCase;

/** Nilai Penugasan otomatis masuk Daftar Nilai Sumatif berdasarkan judul tugas (LM 1, STS Praktik, …). */
class GradeBookAssignmentSyncTest extends TestCase
{
    public function test_judul_tugas_menentukan_kolom(): void
    {
        $t = fn ($s, $l = []) => AssignmentGradeSync::target($s, $l);
        $this->assertSame('lm0', $t('LM 1'));
        $this->assertSame('lm0', $t('LM1 - Teks Prosedur'));
        $this->assertSame('lm1', $t('Tugas lm-2: Persamaan'));
        $this->assertSame('lm9', $t('LM 10'));
        $this->assertSame('lm2', $t('Lingkup Materi 3'));
        $this->assertNull($t('LM 11'));
        $this->assertNull($t('Film 1'));
        $this->assertNull($t('Latihan soal bab 3'));
        $this->assertSame('sts_nontes', $t('STS Praktik'));
        $this->assertSame('sts_nontes', $t('PTS Non Tes'));
        $this->assertSame('sts_tes', $t('STS Tes Tulis'));
        $this->assertSame('sts_tes', $t('STS'));
        $this->assertSame('sas_nontes', $t('SAS praktek memasak'));
        $this->assertSame('sas_tes', $t('PAS Tes'));
        $this->assertSame('lm3', $t('teks  prosedur', ['', '', '', 'Teks Prosedur']));
        $this->assertSame('LM 1', AssignmentGradeSync::label('lm0'));
        $this->assertSame('STS Praktik', AssignmentGradeSync::label('sts_nontes'));
        $this->assertSame('SAS Tes', AssignmentGradeSync::label('sas_tes'));
    }

    public function test_nilai_tugas_otomatis_masuk_daftar_nilai(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        $api = fn ($p) => $this->at($s['school'], 'api/'.$p);
        $guru = fn () => $this->actingAs($s['teacher']->user);
        $sid = $s['student']->id;
        [$lm1, $lm1b, $sts, $lain, $lm7, $fis] = $this->tenant()->run($s['school'], function () use ($s) {
            Schedule::create(['classroom_id' => $s['classroom']->id, 'teacher_id' => $s['teacher']->id, 'subject' => 'Matematika', 'day' => 1, 'period_start' => 1, 'period_count' => 2]);
            $mk = fn ($title, $subject = 'Matematika') => Assignment::create(['teacher_id' => $s['teacher']->id, 'classroom_id' => $s['classroom']->id, 'subject' => $subject,
                'title' => $title, 'due_date' => $s['school']->localNow()->toDateString(), 'due_time' => '23:59']);

            return [$mk('LM 1 - Bilangan'), $mk('LM 1 Remedial'), $mk('STS Praktik'), $mk('Latihan bab 3'), $mk('LM 7 Proyek'), $mk('LM 1', 'Fisika')];
        });
        $this->tenant()->forget();

        // Daftar tugas menampilkan kolom tujuan.
        $L = collect($guru()->getJson($api('assignments'))->assertOk()->json())->keyBy('id');
        $this->assertSame('LM 1', $L[$lm1->id]['grade_column']);
        $this->assertNull($L[$lain->id]['grade_column']);

        // Menilai tugas "LM 1 …" membuat buku nilai & mengisi LM 1.
        $r = $guru()->putJson($api("assignments/{$lm1->id}/grades/$sid"), ['score' => 80])->assertOk()->json();
        $this->assertStringContainsString('kolom LM 1', $r['message']);
        $book = $r['grade_book']['id'];
        $b = $guru()->getJson($api("grade-books/$book"))->assertOk()->json();
        $this->assertSame('Matematika', $b['subject']);
        $this->assertEquals(80, $b['students'][0]['entry']['lm'][0]);
        $this->assertCount(2, $b['links']['lm0']);

        // Dua tugas berkode sama → rerata; tugas lain tidak mengubah apa pun.
        $guru()->putJson($api("assignments/{$lm1b->id}/grades/$sid"), ['score' => 91])->assertOk();
        $guru()->putJson($api("assignments/{$lain->id}/grades/$sid"), ['score' => 10])->assertOk()->assertJsonPath('grade_book', null);
        $guru()->putJson($api("assignments/{$sts->id}/grades/$sid"), ['score' => 77.5])->assertOk();
        $guru()->putJson($api("assignments/{$fis->id}/grades/$sid"), ['score' => 60])->assertOk(); // mapel lain → buku nilai Fisika sendiri
        $e = $guru()->getJson($api("grade-books/$book"))->json('students.0');
        $this->assertEquals(85.5, $e['entry']['lm'][0]);
        $this->assertEquals(77.5, $e['entry']['sts_nontes']);
        $this->assertNull($e['entry']['sts_tes']);

        // LM 7 di buku berisi 5 LM → jumlah LM bertambah otomatis.
        $guru()->putJson($api("assignments/{$lm7->id}/grades/$sid"), ['score' => 70])->assertOk();
        $b = $guru()->getJson($api("grade-books/$book"))->assertJsonPath('lm_count', 7)->json();
        $this->assertEquals(70, $b['students'][0]['entry']['lm'][6]);

        // Nilai manual guru di kolom tertaut ditimpa saat tugas dinilai ulang; menghapus nilai tugas mengosongkan sel bila tak ada tugas lain.
        $guru()->putJson($api("assignments/{$sts->id}/grades/$sid"), ['score' => null, 'feedback' => 'ulang'])->assertOk();
        $this->assertNull($guru()->getJson($api("grade-books/$book"))->json('students.0.entry.sts_nontes'));
        $guru()->putJson($api("assignments/{$lm1b->id}/grades/$sid"), ['score' => null])->assertOk();
        $this->assertEquals(80, $guru()->getJson($api("grade-books/$book"))->json('students.0.entry.lm.0'));

        // Tarik ulang manual.
        $guru()->putJson($api("grade-books/$book/entries"), ['rows' => [['student_id' => $sid, 'lm' => [50, 66]]]])->assertOk();
        $r = $guru()->postJson($api("grade-books/$book/sync"))->assertOk()->json();
        $this->assertEquals(80, $r['students'][0]['entry']['lm'][0]);
        $this->assertEquals(66, $r['students'][0]['entry']['lm'][1]);    // kolom tanpa tugas tidak disentuh
        $this->actingAs($s['admin'])->postJson($api("grade-books/$book/sync"))->assertForbidden();

        // Ekspor format baru tetap jalan.
        $guru()->get($api("grade-books/$book/export"))->assertOk();
    }

    public function test_semester_terkunci_tidak_diubah(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        $api = fn ($p) => $this->at($s['school'], 'api/'.$p);
        $a = $this->tenant()->run($s['school'], function () use ($s) {
            $s['school']->forceFill(['settings' => array_replace($s['school']->settings ?? [], ['locked_terms' => [$s['school']->currentTerm()]])])->save();

            return Assignment::create(['teacher_id' => $s['teacher']->id, 'classroom_id' => $s['classroom']->id, 'subject' => 'Matematika',
                'title' => 'LM 2', 'due_date' => $s['school']->localNow()->toDateString(), 'due_time' => '23:59']);
        });
        $this->tenant()->forget();
        $this->actingAs($s['teacher']->user)->putJson($api("assignments/{$a->id}/grades/{$s['student']->id}"), ['score' => 90])->assertOk()->assertJsonPath('grade_book', null);
    }

    public function test_periode_dari_tanggal(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        $this->tenant()->run($s['school'], function () use ($s) {
            $sc = $s['school']->fresh();
            $y = $sc->currentAcademicYear();
            [$a, $b] = $sc->academicYearRange($y);
            $this->assertSame('Gasal '.$y, AssignmentGradeSync::termOf($sc, $a));
            $this->assertSame('Genap '.$y, AssignmentGradeSync::termOf($sc, $b));
            [$y1] = explode('/', $y);
            $this->assertSame('Genap '.($y1 - 1).'/'.$y1, AssignmentGradeSync::termOf($sc, \Carbon\CarbonImmutable::parse($a)->subDay()->toDateString()));
        });
    }
}
