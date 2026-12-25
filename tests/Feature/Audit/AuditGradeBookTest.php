<?php

namespace Tests\Feature\Audit;

use App\Models\GradeEntry;
use App\Models\Schedule;
use Tests\TestCase;

class AuditGradeBookTest extends TestCase
{
    /** Layar guru yang lama terbuka hanya mengirim sel yang diketik: nilai STS dari CBT/Penugasan yang masuk di server tidak tertimpa. */
    public function test_simpan_sebagian_tidak_menimpa_nilai_sinkron(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkaudit4']);
        $api = fn ($p) => $this->at($s['school'], 'api/'.$p);
        $this->tenant()->run($s['school'], fn () => Schedule::create(['classroom_id' => $s['classroom']->id, 'teacher_id' => $s['teacher']->id, 'subject' => 'Matematika', 'day' => 1, 'period_start' => 1, 'period_count' => 2]));
        $this->tenant()->forget();
        $guru = fn () => $this->actingAs($s['teacher']->user);
        $id = $guru()->postJson($api('grade-books'), ['classroom_id' => $s['classroom']->id, 'subject' => 'Matematika'])->assertOk()->json('id');
        $sid = $s['student']->id;
        $guru()->putJson($api("grade-books/$id/entries"), ['rows' => [['student_id' => $sid, 'lm' => [80, 90]]]])->assertOk();

        // Nilai CBT masuk di server (seperti AssignmentGradeSync).
        $this->tenant()->run($s['school'], fn () => GradeEntry::query()->where('grade_book_id', $id)->update(['sts_tes' => 77]));
        $this->tenant()->forget();

        // Guru mengetik LM 3 saja (format baru: objek indeks → nilai).
        $guru()->putJson($api("grade-books/$id/entries"), ['rows' => [['student_id' => $sid, 'lm' => ['2' => 85]]]])->assertOk();
        $e = $guru()->getJson($api("grade-books/$id"))->json('students.0.entry');
        $this->assertEquals([80, 90, 85], array_slice($e['lm'], 0, 3));
        $this->assertEquals(77, $e['sts_tes']);

        // Klien lama (daftar penuh + semua kolom) tetap berfungsi seperti dulu.
        $guru()->putJson($api("grade-books/$id/entries"), ['rows' => [['student_id' => $sid, 'lm' => [70], 'sts_nontes' => 60, 'sts_tes' => null, 'sas_nontes' => null, 'sas_tes' => null]]])->assertOk();
        $e = $guru()->getJson($api("grade-books/$id"))->json('students.0.entry');
        $this->assertEquals(70, $e['lm'][0]);
        $this->assertEquals(60, $e['sts_nontes']);
        $this->assertNull($e['sts_tes']);
    }
}
