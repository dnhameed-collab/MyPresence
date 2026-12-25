<?php

namespace Tests\Feature\Platform;

use App\Enums\SchoolStatus;
use App\Services\Ops\OffsiteBackup;
use App\Services\Platform\SchoolBackup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Hapus otomatis 30 hari setelah langganan berakhir + salinan backup di luar server. */
class PurgeExpiredTest extends TestCase
{
    private function expire($school, int $daysAgo, string $type = 'billing'): void
    {
        $school->forceFill(['status' => SchoolStatus::Suspended, 'suspension_type' => $type, 'suspended_at' => now()->subDays($daysAgo - 7),
            'active_until' => now()->subDays($daysAgo)])->save();
    }

    public function test_peringatan_dulu_lalu_hapus_setelah_7_hari(): void
    {
        Storage::fake('local');
        $s = $this->makeSchool(['subdomain' => 'lama']);
        $other = $this->makeSchool(['subdomain' => 'aktif']);
        $this->expire($s['school'], 90); // sudah lama kedaluwarsa saat fitur dipasang

        $this->artisan('lifecycle:purge-expired')->assertSuccessful();
        $this->assertNotNull($s['school']->fresh()->setting('purge.warned_at'));
        $this->assertSame(1, DB::table('students')->where('school_id', $s['school']->id)->count(), 'belum boleh dihapus pada hari peringatan');
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $s['admin']->id)->where('type', 'data_purge_warning')->count());

        $this->travel(6)->days();
        $this->artisan('lifecycle:purge-expired')->assertSuccessful();
        $this->assertSame(1, DB::table('students')->where('school_id', $s['school']->id)->count(), 'masih dalam 7 hari peringatan');

        $this->travel(1)->days();
        $this->artisan('lifecycle:purge-expired')->assertSuccessful();
        foreach (['students', 'teachers', 'classrooms', 'attendances'] as $t) {
            $this->assertSame(0, DB::table($t)->where('school_id', $s['school']->id)->count(), $t);
        }
        $this->assertNotNull($s['school']->fresh()->setting('purge.done_at'));
        $this->assertSame(1, DB::table('users')->where('id', $s['admin']->id)->count(), 'akun admin (data tagihan) tetap');
        $this->assertSame(1, DB::table('students')->where('school_id', $other['school']->id)->count(), 'sekolah lain utuh');
    }

    public function test_belum_30_hari_blokir_manual_ditahan_dan_bayar_lagi_tidak_dihapus(): void
    {
        Storage::fake('local');
        $baru = $this->makeSchool(['subdomain' => 'baru']);
        $manual = $this->makeSchool(['subdomain' => 'manual']);
        $tahan = $this->makeSchool(['subdomain' => 'tahan']);
        $bayar = $this->makeSchool(['subdomain' => 'bayar']);
        $this->expire($baru['school'], 10);
        $this->expire($manual['school'], 90, 'manual');
        $this->expire($tahan['school'], 90);
        $this->expire($bayar['school'], 90);

        $this->artisan('lifecycle:purge-expired', ['--tahan' => 'tahan'])->assertSuccessful();
        $this->artisan('lifecycle:purge-expired')->assertSuccessful();
        $this->assertNull($baru['school']->fresh()->setting('purge.warned_at'), '10 hari: belum waktunya diperingatkan');
        $this->assertNull($manual['school']->fresh()->setting('purge.warned_at'));
        $this->assertNull($tahan['school']->fresh()->setting('purge.warned_at'));
        $this->assertNotNull($bayar['school']->fresh()->setting('purge.warned_at'));

        // Sekolah membayar → aktif lagi → tanda peringatan hilang, tidak dihapus.
        $bayar['school']->forceFill(['status' => SchoolStatus::Active, 'suspension_type' => null, 'suspended_at' => null, 'active_until' => now()->addYear()])->save();
        $this->travel(8)->days();
        $this->artisan('lifecycle:purge-expired')->assertSuccessful();
        foreach ([$baru, $manual, $tahan, $bayar] as $x) {
            $this->assertSame(1, DB::table('students')->where('school_id', $x['school']->id)->count(), $x['school']->subdomain);
        }
        $this->assertNull($bayar['school']->fresh()->setting('purge.warned_at'));
    }

    public function test_dry_run_tidak_mengubah_apa_pun(): void
    {
        Storage::fake('local');
        $s = $this->makeSchool(['subdomain' => 'lama']);
        $this->expire($s['school'], 90);
        $this->artisan('lifecycle:purge-expired', ['--dry-run' => true])->expectsOutputToContain('lama: peringatan')->assertSuccessful();
        $this->assertNull($s['school']->fresh()->setting('purge.warned_at'));
    }

    public function test_backup_disalin_ke_offsite_dan_rotasinya_ikut(): void
    {
        Storage::fake('local');
        Storage::fake('offsite');
        config(['tenancy.backup_offsite_disk' => 'offsite', 'tenancy.backup_keep' => 2]);
        $s = $this->makeSchool(['subdomain' => 'smkn1']);
        $bk = app(SchoolBackup::class);
        $dir = $bk->dir($s['school']);

        foreach (range(1, 3) as $i) {
            $bk->create($s['school']);
            $this->travel(1)->minutes();
        }
        $local = Storage::disk('local')->files($dir);
        $this->assertCount(2, $local);
        $this->assertEqualsCanonicalizing($local, Storage::disk('offsite')->files($dir), 'isi offsite sama dengan lokal, termasuk rotasi');
        $this->assertTrue(OffsiteBackup::check()['ok']);

        config(['tenancy.backup_offsite_disk' => null]);
        $this->assertFalse(OffsiteBackup::check()['ok']);
    }
}
