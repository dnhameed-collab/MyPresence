<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Extracurricular;
use App\Models\ExtracurricularAttendance;
use App\Models\ExtracurricularSession;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\ExtracurricularService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Ekskul: admin → guru koordinator → pengurus siswa → pertemuan, QR statis, presensi, validasi, rekap, leger. */
class ExtracurricularTest extends TestCase
{
    private function setup2(): array
    {
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        School::query()->whereKey($s['school']->id)->update(['plan' => 'pro']);
        $s['second'] = $this->tenant()->run($s['school'], function () use ($s) {
            $u = User::factory()->create(['role' => Role::Student, 'username' => '1002', 'password' => '2009-05-13']);
            $st = Student::create(['user_id' => $u->id, 'nis' => '1002', 'name' => 'Bima Putra', 'classroom_id' => $s['classroom']->id]);
            UserDevice::create(['user_id' => $u->id, 'token_hash' => hash('sha256', str_repeat('e', 32).'x'), 'name' => 'Android']);
            $st->setRelation('user', $u);

            return $st;
        });
        $this->tenant()->forget();

        return $s;
    }

    public function test_alur_lengkap_ekskul_dengan_qr_statis(): void
    {
        $s = $this->setup2();
        $api = fn ($p) => $this->at($s['school'], 'api/'.$p);
        $admin = fn () => $this->actingAs($s['admin']);
        $guru = fn () => $this->actingAs($s['teacher']->user);
        $siswa = fn () => $this->fromDevice($s['deviceToken'])->actingAs($s['student']->user);
        $sid = $s['student']->id;
        $sid2 = $s['second']->id;

        // 1–2. Admin membuat ekskul & menunjuk guru koordinator. Guru lain/siswa tidak bisa membuat.
        $guru()->postJson($api('ekskul'), ['name' => 'Pramuka'])->assertForbidden();
        $id = $admin()->postJson($api('ekskul'), ['name' => 'Pramuka', 'category' => 'Organisasi', 'day' => 5, 'starts_at' => '14:00', 'ends_at' => '16:00',
            'location' => 'Lapangan', 'quota' => 2, 'teacher_id' => $s['teacher']->id])->assertCreated()->assertJsonPath('item.code', 'EKS-001')->json('item.id');
        $guru()->getJson($api('ekskul'))->assertOk()->assertJsonCount(1, 'items');

        // 3. Guru menambah anggota (pilih siswa + NIS), kuota ditegakkan.
        $guru()->getJson($api("ekskul/$id/candidates?q=Aulia"))->assertOk()->assertJsonPath('0.id', $sid);
        $guru()->postJson($api("ekskul/$id/members"), ['student_ids' => [$sid], 'nis' => "1002\n9999"])->assertOk()->assertJsonFragment(['message' => '2 anggota ditambahkan. NIS tidak ditemukan: 9999.']);
        $this->tenant()->run($s['school'], function () use ($s) {
            $u = User::factory()->create(['role' => Role::Student, 'username' => '1003']);
            Student::create(['user_id' => $u->id, 'nis' => '1003', 'name' => 'Citra', 'classroom_id' => $s['classroom']->id]);
        });
        $this->tenant()->forget();
        $guru()->postJson($api("ekskul/$id/members"), ['nis' => '1003'])->assertStatus(422); // kuota 2

        // 4. Guru menunjuk koordinator siswa + izin mencatat.
        $show = $guru()->getJson($api("ekskul/$id"))->assertOk()->assertJsonPath('can_manage', true);
        $mid = collect($show->json('members'))->firstWhere('student.id', $sid)['member_id'];
        $guru()->putJson($api("ekskul/$id/members/$mid"), ['can_record' => true])->assertStatus(422); // belum pengurus
        $guru()->putJson($api("ekskul/$id/members/$mid"), ['role' => 'koordinator'])->assertOk();
        $guru()->putJson($api("ekskul/$id/members/$mid"), ['can_record' => true, 'grade' => 'A'])->assertOk();
        $siswa()->getJson($api("ekskul/$id"))->assertOk()->assertJsonPath('access', 'recorder')->assertJsonPath('qr', null);

        // QR statis: siswa scan di luar jadwal & belum dibuka → ditolak.
        $payload = $show->json('qr.payload');
        $this->assertMatchesRegularExpression('/^MPE-\d+-[A-Z0-9]{8}$/', $payload);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00', 'Asia/Jakarta')); // Selasa
        $siswa()->postJson($api('ekskul-scan'), ['code' => $payload])->assertStatus(422)->assertJsonValidationErrors('code');

        // Pada jam jadwal (Jumat 13:40) scan pertama membuat pertemuan otomatis.
        $this->travelTo(CarbonImmutable::parse('2026-12-11 13:40', 'Asia/Jakarta'));
        $siswa()->postJson($api('ekskul-scan'), ['code' => $payload])->assertOk()->assertJsonPath('attendance.status', 'H')->assertJsonPath('attendance.number', 1);
        $siswa()->postJson($api('ekskul-scan'), ['code' => $payload])->assertOk(); // scan ulang aman
        // Siswa bukan anggota / QR salah ditolak.
        $siswa()->postJson($api('ekskul-scan'), ['code' => 'MPE-'.$id.'-AAAAAAAA'])->assertStatus(422);

        // Pengurus (recorder) mencatat izin untuk anggota lain & mengisi jurnal; tidak bisa validasi.
        $sess = ExtracurricularSession::query()->withoutGlobalScopes()->value('id');
        $siswa()->putJson($api("ekskul/sessions/$sess/attendance"), ['rows' => [['student_id' => $sid2, 'status' => 'I', 'note' => 'Lomba']]])->assertOk();
        $siswa()->putJson($api("ekskul/sessions/$sess"), ['topic' => 'PBB dan kedisiplinan', 'result' => 'Formasi dasar'])->assertOk();
        $siswa()->postJson($api("ekskul/sessions/$sess/validate"))->assertForbidden();

        // Guru menutup & memvalidasi → terkunci.
        $guru()->postJson($api("ekskul/sessions/$sess/validate"))->assertOk();
        $siswa()->putJson($api("ekskul/sessions/$sess"), ['topic' => 'x'])->assertStatus(422);
        $siswa()->postJson($api('ekskul-scan'), ['code' => $payload])->assertOk(); // sudah H, tetap OK (tidak berubah)

        // Rekap & ringkasan siswa.
        $r = collect($guru()->getJson($api("ekskul/$id"))->json('members'))->keyBy('student.id');
        $this->assertSame([1, 0, 1], [$r[$sid]['H'], $r[$sid2]['H'], $r[$sid2]['I']]);
        $this->assertSame(100.0, (float) $r[$sid]['percent']);
        $siswa()->getJson($api('ekskul-mine'))->assertOk()->assertJsonPath('items.0.recap.H', 1)->assertJsonPath('items.0.role', 'koordinator');
        $guru()->get($api("ekskul/$id/export"))->assertOk();
        $admin()->getJson($api('ekskul-overview'))->assertOk()->assertJsonPath('items.0.unvalidated', 0);

        // Perbarui QR → QR lama tidak berlaku.
        $guru()->postJson($api("ekskul/$id/qr/rotate"))->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 14:10', 'Asia/Jakarta'));
        $siswa()->postJson($api('ekskul-scan'), ['code' => $payload])->assertStatus(422);
        $siswa()->get($this->at($s['school'], 'ekskul/cetak-qr?id='.$id))->assertForbidden();
        $guru()->get($this->at($s['school'], 'ekskul/cetak-qr?id='.$id))->assertOk()->assertSee('Pramuka');

        // Pertemuan manual oleh guru + tutup → yang belum presensi jadi Alpa.
        $new = $guru()->postJson($api("ekskul/$id/sessions"), ['date' => '2026-12-15'])->assertCreated()->json('session.id');
        $guru()->postJson($api("ekskul/sessions/$new/close"))->assertOk();
        $this->assertSame(2, ExtracurricularAttendance::query()->withoutGlobalScopes()->where('extracurricular_session_id', $new)->where('status', 'A')->count());
        $this->assertSame(2, ExtracurricularSession::query()->withoutGlobalScopes()->find($new)->number); // urut tanggal

        // Predikat ekskul mengisi Leger setelah dikirim, bila nama ekskul ada di master leger (rinci: EkskulRaporTest).
        $this->tenant()->run($s['school'], function () use ($s, $sid) {
            $school = School::find($s['school']->id);
            $settings = $school->settings ?? [];
            data_set($settings, 'leger.structure', ['subjects' => [['name' => 'Matematika', 'mastered' => '', 'needs' => '']], 'extracurriculars' => ['Pramuka', 'PMR']]);
            $school->forceFill(['settings' => $settings])->save();
            app(\App\Services\ExtracurricularService::class)->sendGrades(\App\Models\Extracurricular::firstOrFail(), $s['teacher']->user);
            $row = collect(app(\App\Services\LegerService::class)->sheet($school, $s['classroom'])['rows'] ?? [])->firstWhere('student.id', $sid);
            $this->assertSame(['A', ''], $row['extras']);
        });
        $this->tenant()->forget();

        // Ekskul ber-riwayat tidak bisa dihapus; Starter terkunci.
        $admin()->deleteJson($api("ekskul/$id"))->assertStatus(422);
        School::query()->whereKey($s['school']->id)->update(['plan' => 'starter']);
        $siswa()->getJson($api('ekskul-mine'))->assertForbidden()->assertJsonPath('code', 'plan_locked');
    }

    public function test_guru_lain_dan_sekolah_lain_tidak_bisa_akses(): void
    {
        $s = $this->setup2();
        $id = $this->tenant()->run($s['school'], fn () => Extracurricular::create(['name' => 'Futsal'])->id);
        $this->tenant()->forget();
        $this->actingAs($s['teacher']->user)->getJson($this->at($s['school'], "api/ekskul/$id"))->assertNotFound(); // bukan koordinatornya
        // Menu Ekstrakurikuler hanya untuk guru pembina: flag is_ekskul_coach di /api/me.
        $this->actingAs($s['teacher']->user)->getJson($this->at($s['school'], 'api/me'))->assertOk()->assertJsonPath('user.teacher.is_ekskul_coach', false);
        $this->tenant()->run($s['school'], fn () => Extracurricular::whereKey($id)->update(['teacher_id' => $s['teacher']->id]));
        $this->tenant()->forget();
        $this->actingAs($s['teacher']->user)->getJson($this->at($s['school'], 'api/me'))->assertJsonPath('user.teacher.is_ekskul_coach', true);
        $this->tenant()->run($s['school'], fn () => Extracurricular::whereKey($id)->update(['teacher_id' => null]));
        $this->tenant()->forget();
        $this->fromDevice($s['deviceToken'])->actingAs($s['student']->user)->getJson($this->at($s['school'], "api/ekskul/$id"))->assertNotFound(); // bukan anggota

        $o = $this->makeSchool(['subdomain' => 'smkn2']);
        School::query()->whereKey($o['school']->id)->update(['plan' => 'pro']);
        $this->actingAs($o['admin'])->getJson($this->at($o['school'], "api/ekskul/$id"))->assertNotFound();
        $this->assertNotNull(app(ExtracurricularService::class));
    }

    public function test_siswa_daftar_maks_tiga_dan_pembina_acc(): void
    {
        $s = $this->setup2();
        $api = fn ($p) => $this->at($s['school'], 'api/'.$p);
        $siswa = fn () => $this->fromDevice($s['deviceToken'])->actingAs($s['student']->user);
        $guru = fn () => $this->actingAs($s['teacher']->user);
        $ids = $this->tenant()->run($s['school'], fn () => collect(['Pramuka', 'Futsal', 'PMR', 'Tari', 'Paskibra'])
            ->map(fn ($n, $i) => Extracurricular::create(['name' => $n, 'teacher_id' => $i < 4 ? $s['teacher']->id : null, 'quota' => $n === 'Tari' ? 1 : null])->id)->all());
        $this->tenant()->forget();
        [$pramuka, $futsal, $pmr, $tari, $paskibra] = $ids;

        $siswa()->getJson($api('ekskul-catalog'))->assertOk()->assertJsonPath('max', 3)->assertJsonCount(5, 'items');
        $siswa()->postJson($api("ekskul/$paskibra/register"))->assertStatus(422); // belum ada pembina
        foreach ([$pramuka, $futsal, $pmr] as $e) {
            $siswa()->postJson($api("ekskul/$e/register"))->assertCreated();
        }
        $siswa()->postJson($api("ekskul/$pramuka/register"))->assertStatus(422); // sudah menunggu
        $siswa()->postJson($api("ekskul/$tari/register"))->assertStatus(422)->assertJsonFragment(['message' => 'Maksimal 3 ekskul. Batalkan salah satu pendaftaran dulu.']);
        $siswa()->getJson($api('ekskul-catalog'))->assertJsonPath('used', 3);

        // Menunggu ACC: belum anggota (tidak bisa scan, tidak muncul di Ekskul-Ku).
        $siswa()->getJson($api('ekskul-mine'))->assertJsonCount(0, 'items');
        $siswa()->deleteJson($api("ekskul/$pmr/register"))->assertOk();

        // Admin menunjuk guru sebagai pembina → guru mendapat notifikasi (sekali, tidak berulang saat disimpan lagi).
        $this->actingAs($s['admin'])->putJson($api("ekskul/$paskibra"), ['teacher_id' => $s['teacher']->id])->assertOk();
        $this->actingAs($s['admin'])->putJson($api("ekskul/$paskibra"), ['teacher_id' => $s['teacher']->id, 'location' => 'Lapangan'])->assertOk();
        $this->assertSame(1, \DB::table('user_notifications')->where('user_id', $s['teacher']->user->id)->where('title', 'Anda pembina Paskibra')->count());
        $this->actingAs($s['admin'])->putJson($api("ekskul/$paskibra"), ['teacher_id' => null])->assertOk();

        // Dashboard guru pembina menampilkan pendaftar menunggu ACC; notifikasi membuka tab Anggota.
        $dash = collect($guru()->getJson($api('dashboard'))->assertOk()->json('ekskul'))->keyBy('name');
        $this->assertSame([1, 1, 0, 0], [$dash['Pramuka']['pending'], $dash['Futsal']['pending'], $dash['PMR']['pending'], $dash['Tari']['pending']]);
        $this->assertFalse($dash->has('Paskibra'));
        $this->assertStringEndsWith("#/ekskul?id=$pramuka&tab=anggota", \DB::table('user_notifications')->where('user_id', $s['teacher']->user->id)->where('title', 'like', 'Pendaftar baru%')->orderBy('id')->value('url'));

        // Muncul di portal guru pembina → ACC / tolak.
        $this->assertSame(1, collect($guru()->getJson($api('ekskul'))->assertOk()->json('items'))->firstWhere('name', 'Pramuka')['pending']);
        $d = $guru()->getJson($api("ekskul/$pramuka"))->assertOk()->assertJsonCount(1, 'pending');
        $mid = $d->json('pending.0.member_id');
        $guru()->postJson($api("ekskul/$pramuka/members/$mid/approve"))->assertOk();
        $guru()->postJson($api("ekskul/$pramuka/members/$mid/approve"))->assertStatus(422);
        $fm = $guru()->getJson($api("ekskul/$futsal"))->json('pending.0.member_id');
        $guru()->postJson($api("ekskul/$futsal/members/$fm/reject"), ['note' => 'Kuota tim penuh'])->assertOk();

        $siswa()->getJson($api('ekskul-mine'))->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'Pramuka');
        $c = collect($siswa()->getJson($api('ekskul-catalog'))->assertJsonPath('used', 1)->json('items'))->keyBy('id');
        $this->assertSame(['aktif', 'ditolak', null], [$c[$pramuka]['my_status'], $c[$futsal]['my_status'], $c[$pmr]['my_status']]);
        $siswa()->deleteJson($api("ekskul/$pramuka/register"))->assertStatus(422); // anggota tidak bisa batal sendiri

        // Daftar lagi setelah ditolak boleh; kuota penuh ditolak.
        $siswa()->postJson($api("ekskul/$futsal/register"))->assertCreated();
        $this->tenant()->run($s['school'], fn () => \App\Models\ExtracurricularMember::create(['extracurricular_id' => $tari, 'student_id' => $s['second']->id, 'academic_year' => School::find($s['school']->id)->currentAcademicYear()]));
        $this->tenant()->forget();
        $siswa()->postJson($api("ekskul/$tari/register"))->assertStatus(422)->assertJsonFragment(['message' => 'Kuota Tari sudah penuh.']);

        // Admin memantau rekap jurnal.
        $this->actingAs($s['admin'])->getJson($api('ekskul-journals'))->assertOk()->assertJsonPath('summary.sessions', 0);
        $this->actingAs($s['admin'])->get($api('ekskul-journals/export'))->assertOk();
        $guru()->getJson($api('ekskul-journals'))->assertForbidden();
    }
}
