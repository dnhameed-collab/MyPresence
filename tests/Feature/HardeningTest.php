<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\Journal;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Celah yang ditemukan saat pemeriksaan bug: sesi, zona waktu, hapus kelas, nama pengguna bentrok. */
class HardeningTest extends TestCase
{
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->makeSchool(['subdomain' => 'smkn1']);
        $this->tenant()->forget();
    }

    private function url(string $path): string
    {
        return $this->at($this->s['school'], $path);
    }

    /** Login sungguhan (bukan actingAs) supaya sesi diperlakukan seperti di browser. */
    private function loginTeacher(): void
    {
        $this->postJson($this->url('api/auth/login'), ['username' => '3301010101', 'password' => 'rahasia123'])->assertOk();
        $this->freshGuard();
    }

    /** Request berikutnya membaca ulang pengguna dari sesi + database, seperti proses PHP baru. */
    private function freshGuard(): void
    {
        $this->tenant()->forget();
        $this->app['auth']->forgetGuards();
    }

    private function inSchool(\Closure $fn): mixed
    {
        $r = $this->tenant()->run($this->s['school'], $fn);
        $this->tenant()->forget();

        return $r;
    }

    public function test_akun_yang_dinonaktifkan_langsung_keluar_dari_sesi_yang_masih_aktif(): void
    {
        $this->loginTeacher();
        $this->getJson($this->url('api/classrooms'))->assertOk();
        $this->freshGuard();

        $this->inSchool(fn () => User::query()->where('username', '3301010101')->first()->forceFill(['is_active' => false])->save());
        $this->freshGuard();

        $this->getJson($this->url('api/classrooms'))->assertUnauthorized();
        $this->freshGuard();
        $this->getJson($this->url('api/me'))->assertUnauthorized();
    }

    public function test_reset_password_mengakhiri_sesi_lama(): void
    {
        $this->loginTeacher();
        $this->getJson($this->url('api/classrooms'))->assertOk();
        $this->freshGuard();

        // Admin mereset password (mis. HP guru hilang / akun dibajak).
        $this->inSchool(fn () => User::query()->where('username', '3301010101')->first()->forceFill(['password' => 'baru-sekali-99'])->save());
        $this->freshGuard();

        $this->getJson($this->url('api/classrooms'))->assertUnauthorized();
    }

    public function test_ganti_password_sendiri_tetap_masuk(): void
    {
        $this->loginTeacher();
        $this->putJson($this->url('api/me/password'), ['current_password' => 'rahasia123', 'password' => 'pilihanku-2026', 'password_confirmation' => 'pilihanku-2026'])->assertOk();
        $this->freshGuard();

        $this->getJson($this->url('api/classrooms'))->assertOk();
    }

    public function test_catat_manual_absensi_guru_pagi_hari_memakai_tanggal_sekolah(): void
    {
        // 06.30 WIB hari Senin 16 Nov = masih 15 Nov menurut UTC.
        $this->travelTo(CarbonImmutable::parse('2026-11-16 06:30', 'Asia/Jakarta'));
        $this->actingAs($this->s['admin'])->postJson($this->url('api/teacher-attendance/manual'), [
            'teacher_id' => $this->s['teacher']->id, 'date' => '2026-11-16',
        ])->assertOk();
        // Besok tetap ditolak.
        $this->actingAs($this->s['admin'])->postJson($this->url('api/teacher-attendance/manual'), [
            'teacher_id' => $this->s['teacher']->id, 'date' => '2026-11-17',
        ])->assertUnprocessable();
    }

    public function test_hapus_kelas_yang_masih_berisi_data_ditolak(): void
    {
        $id = $this->s['classroom']->id;
        $this->inSchool(function () use ($id) {
            Journal::create(['teacher_id' => $this->s['teacher']->id, 'classroom_id' => $id, 'date' => '2026-11-02', 'period_start' => 1, 'period_end' => 1,
                'subject' => 'IPA', 'topic' => 'Sel', 'present' => 1, 'sick' => 0, 'permit' => 0, 'absent' => 0, 'total' => 1]);
        });

        // Masih ada siswa.
        $this->actingAs($this->s['admin'])->deleteJson($this->url("api/classrooms/{$id}"))->assertUnprocessable();
        // Siswa sudah dipindah, tetapi jurnal masih ada: hapus kelas akan ikut menghapus jurnal.
        $this->inSchool(fn () => Student::query()->where('classroom_id', $id)->update(['classroom_id' => null]));
        $this->actingAs($this->s['admin'])->deleteJson($this->url("api/classrooms/{$id}"))->assertUnprocessable();
        $this->assertSame(1, $this->inSchool(fn () => Journal::query()->count()));

        // Kelas kosong boleh dihapus.
        $empty = $this->inSchool(fn () => Classroom::create(['name' => 'X-KOSONG'])->id);
        $this->actingAs($this->s['admin'])->deleteJson($this->url("api/classrooms/{$empty}"))->assertNoContent();
        $this->assertSame(0, $this->inSchool(fn () => Assignment::query()->count()));
    }

    public function test_nis_atau_nik_yang_bentrok_dengan_akun_lain_ditolak_bukan_error_server(): void
    {
        $admin = $this->s['admin'];
        // NIS sama dengan NIK guru.
        $this->actingAs($admin)->postJson($this->url('api/students'), ['nis' => '3301010101', 'name' => 'Budi'])
            ->assertUnprocessable()->assertJsonValidationErrors('nis');
        // Ubah NIS siswa menjadi username admin.
        $this->actingAs($admin)->putJson($this->url('api/students/'.$this->s['student']->id), ['nis' => 'admin', 'name' => 'Aulia Rahma'])
            ->assertUnprocessable()->assertJsonValidationErrors('nis');
        // NIK sama dengan NIS siswa.
        $this->actingAs($admin)->postJson($this->url('api/teachers'), ['nik' => '1001', 'name' => 'Sari'])
            ->assertUnprocessable()->assertJsonValidationErrors('nik');
        // NIK dengan spasi yang setelah dirapikan sama dengan NIK terdaftar.
        $this->actingAs($admin)->postJson($this->url('api/teachers'), ['nik' => '33010 10101', 'name' => 'Sari'])
            ->assertUnprocessable()->assertJsonValidationErrors('nik');
        $this->assertSame(1, $this->inSchool(fn () => Teacher::query()->count()));

        // Menyimpan ulang siswa tanpa mengubah NIS tetap boleh.
        $this->actingAs($admin)->putJson($this->url('api/students/'.$this->s['student']->id), ['nis' => '1001', 'name' => 'Aulia R.', 'classroom_id' => $this->s['classroom']->id])->assertOk();
    }

    public function test_teks_panjang_dan_parameter_url_berbentuk_daftar_tidak_membuat_error(): void
    {
        $admin = $this->s['admin'];
        // 60 kelas sekaligus: daftar namanya melebihi 255 karakter kolom log aktivitas.
        $this->actingAs($admin)->post($this->url('kelas/otomatis'), ['count' => 20, 'style' => 'number', 'program' => 'TEKNIK KOMPUTER', 'grades' => ['X', 'XI', 'XII']])
            ->assertRedirect()->assertSessionHas('ok');
        $this->actingAs($admin)->get($this->url('data-siswa?q[]=a&status[]=b'))->assertOk();
        $this->actingAs($admin)->getJson($this->url('api/students?q[]=a'))->assertOk();
    }

    public function test_kuota_unduhan_harian_berganti_tengah_malam_waktu_sekolah(): void
    {
        $this->inSchool(function () {
            $user = User::query()->where('username', '1001')->firstOrFail();
            $item = new \App\Models\LibraryItem(['type' => 'file', 'allow_download' => true, 'download_limit' => 1]);
            $item->id = 999;
            $item->forceFill(['created_by' => null]);
            // Unduhan kemarin pukul 23.00 WIB tidak mengurangi jatah hari ini pukul 06.00 WIB.
            \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
            $this->travelTo(CarbonImmutable::parse('2026-11-15 23:00', 'Asia/Jakarta')->utc());
            \App\Models\LibraryAccessLog::create(['library_item_id' => 999, 'user_id' => $user->id, 'user_name' => $user->name, 'role' => 'student', 'event' => 'download']);
            \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
            $this->travelTo(CarbonImmutable::parse('2026-11-16 06:00', 'Asia/Jakarta')->utc());
            $this->assertSame(1, app(\App\Services\Library\LibraryProtection::class)->downloadsLeft($item, $user));
        });
    }

    public function test_tampilan_tidak_memakai_skrip_yang_diblokir_csp(): void
    {
        $bad = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $file) {
            // Atribut onclick/onsubmit selalu diblokir CSP; <script> inline wajib ber-@nonce.
            if (preg_match('/<script>|\son(click|submit|change|input|load|error)="/', $file->getContents())) {
                $bad[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $bad);
    }

    public function test_skrip_pwa_tidak_membuat_handler_inline(): void
    {
        // HTML yang dibangun JS (innerHTML) juga kena CSP: onclick="..." diblokir. Pakai data-action (csp-actions.js) atau addEventListener.
        $bad = [];
        foreach ([public_path('pwa'), public_path('js')] as $dir) {
            foreach (\Illuminate\Support\Facades\File::files($dir) as $file) {
                if ($file->getExtension() === 'js' && preg_match('/\son(click|submit|change|input|load|error)=["\'\\\\]/', $file->getContents())) {
                    $bad[] = $file->getFilename();
                }
            }
        }
        $this->assertSame([], $bad);
    }
}
