<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Cek residu: baris yatim (sisa sekolah terhapus) & koordinator yatim. Bawaan hanya laporan; --hapus membereskan tanpa menyentuh data sah. */
class CheckResidueTest extends TestCase
{
    public function test_laporan_lalu_bereskan_baris_yatim_dan_koordinator(): void
    {
        $a = $this->makeSchool(['subdomain' => 'smkn1']);
        $b = $this->makeSchool(['subdomain' => 'smkn2']);
        $idB = $b['school']->id;
        $a['school']->update(['settings' => array_merge((array) $a['school']->settings, ['info_coordinators' => ['sarpras' => $a['teacher']->id, 'humas' => 999999]])]);

        // Simulasi sisa lama: sekolah B terhapus saat pemeriksaan kunci asing mati → semua barisnya yatim.
        Schema::disableForeignKeyConstraints();
        DB::table('schools')->where('id', $idB)->delete();
        Schema::enableForeignKeyConstraints();
        $this->assertSame(1, DB::table('students')->where('school_id', $idB)->count());

        // Laporan saja: tidak ada yang berubah.
        $this->artisan('mypresence:cek-residu')->assertSuccessful();
        $this->assertSame(1, DB::table('students')->where('school_id', $idB)->count());
        $this->assertSame(999999, $a['school']->fresh()->settings['info_coordinators']['humas']);

        // Dijawab "tidak" → tetap tidak ada yang berubah.
        $this->artisan('mypresence:cek-residu', ['--hapus' => true, '--tanpa-backup-db' => true])
            ->expectsConfirmation('Bereskan '.$this->actionable().' residu di atas? Backup database penuh dibuat dulu.', 'no')->assertSuccessful();
        $this->assertSame(1, DB::table('students')->where('school_id', $idB)->count());

        $this->artisan('mypresence:cek-residu', ['--hapus' => true, '--tanpa-backup-db' => true])
            ->expectsConfirmation('Bereskan '.$this->actionable().' residu di atas? Backup database penuh dibuat dulu.', 'yes')->assertSuccessful();

        foreach (['users', 'teachers', 'students', 'classrooms'] as $t) {
            $this->assertSame(0, DB::table($t)->where('school_id', $idB)->count(), $t);
        }
        // Sekolah A utuh; koordinator sah tetap, yang yatim dikosongkan.
        $this->assertSame(1, DB::table('students')->where('school_id', $a['school']->id)->count());
        $this->assertSame(['sarpras' => $a['teacher']->id], $a['school']->fresh()->settings['info_coordinators']);

        // Putaran kedua: sudah bersih.
        $this->artisan('mypresence:cek-residu')->expectsOutputToContain('Bersih, tidak ada residu')->assertSuccessful();
    }

    /** Jumlah residu yang akan dibereskan, dihitung sama seperti perintahnya (untuk teks konfirmasi). */
    private function actionable(): int
    {
        $cmd = new \App\Console\Commands\CheckResidue;
        $orphans = (fn () => $this->orphanRows())->call($cmd);
        $coords = (fn () => $this->orphanCoordinators())->call($cmd);
        $homeless = (fn () => $this->homelessUsers())->call($cmd);

        return collect($orphans)->whereIn('rule', ['CASCADE', 'SET NULL'])->sum('count') + collect($coords)->sum(fn ($c) => count($c['stale'])) + $homeless;
    }
}
