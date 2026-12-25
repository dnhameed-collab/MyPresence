<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Enums\SchoolStatus;
use App\Models\School;
use App\Models\User;
use App\Services\Notify\Notifier;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\SchoolReset;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Hapus otomatis data sekolah yang langganannya berakhir lebih dari N hari (Kebijakan Privasi & DPA, bawaan 30 hari).
 *
 * Pengaman:
 *  - Hanya sekolah yang DIBLOKIR karena tagihan (status suspended, suspension_type = billing). Blokir manual tidak disentuh.
 *  - Peringatan dulu ke admin sekolah. Penghapusan baru boleh terjadi paling cepat 7 hari setelah peringatan,
 *    jadi sekolah yang sudah lama kedaluwarsa saat fitur ini dipasang tetap mendapat 7 hari.
 *  - Bila sekolah membayar (blokir dibuka), tanda peringatan dihapus dan hitungan mulai lagi.
 *  - Tahan per sekolah: --tahan=subdomain (mis. sengketa / permintaan aparat), lepas dengan --lepas=subdomain.
 *  - Yang dihapus sama dengan `mypresence:reset-data` tanpa --simpan (guru, siswa, kelas, ekskul, semua kegiatan & berkas).
 *    Tetap disimpan: data sekolah, akun admin, faktur. Backup sebelum hapus ikut terhapus oleh rotasi BACKUP_KEEP.
 */
class PurgeExpiredSchools extends Command
{
    protected $signature = 'lifecycle:purge-expired
        {--dry-run : Tampilkan saja, tanpa mengirim peringatan atau menghapus}
        {--tahan= : Subdomain yang datanya tidak boleh dihapus otomatis}
        {--lepas= : Subdomain yang penahanannya dicabut}';

    protected $description = 'Peringatan lalu penghapusan otomatis data sekolah yang langganannya berakhir lebih dari 30 hari';

    public const WARN_BEFORE_DAYS = 7;

    public function handle(TenantContext $tenant, Notifier $notifier, AuditLogger $audit, SchoolReset $reset): int
    {
        foreach (['tahan' => true, 'lepas' => false] as $opt => $hold) {
            if ($sub = $this->option($opt)) {
                $school = School::query()->where('subdomain', $sub)->first();
                if (! $school) {
                    $this->error("Sekolah {$sub} tidak ditemukan.");

                    return self::FAILURE;
                }
                $this->put($school, 'hold', $hold ? now()->toIso8601String() : null);
                $audit->log($hold ? 'data.purge_hold' : 'data.purge_release', $hold ? 'Penghapusan otomatis 30 hari DITAHAN' : 'Penahanan penghapusan otomatis dicabut', $school, null, [], 'Sistem (CLI)');
                $this->info($hold ? "Penghapusan otomatis {$sub} ditahan." : "Penahanan {$sub} dicabut.");

                return self::SUCCESS;
            }
        }

        $days = (int) config('legal.retention.export_days_after_end', 30);
        $dry = (bool) $this->option('dry-run');
        $now = now();

        // Sekolah yang sudah aktif lagi: bersihkan tanda peringatan lama.
        School::query()->where('status', '!=', SchoolStatus::Suspended->value)->get()
            ->filter(fn (School $s) => $s->setting('purge.warned_at'))
            ->each(fn (School $s) => $dry || $this->put($s, 'warned_at', null));

        $schools = School::query()->where('status', SchoolStatus::Suspended->value)->where('suspension_type', 'billing')->orderBy('id')->get();
        foreach ($schools as $school) {
            $end = self::endedAt($school);
            if (! $end || $school->setting('purge.done_at') || $school->setting('purge.hold')) {
                if ($school->setting('purge.hold')) {
                    $this->line("{$school->subdomain}: ditahan, dilewati");
                }
                continue;
            }
            $due = $end->copy()->addDays($days);
            $warned = $school->setting('purge.warned_at') ? Carbon::parse($school->setting('purge.warned_at')) : null;
            $warnFrom = $due->copy()->subDays(self::WARN_BEFORE_DAYS);

            if (! $warned && $now->gte($warnFrom)) {
                $when = $now->gte($due) ? $now->copy()->addDays(self::WARN_BEFORE_DAYS) : $due;
                $this->line("{$school->subdomain}: peringatan, data dihapus mulai {$when->format('d/m/Y')}");
                if (! $dry) {
                    $this->put($school, 'warned_at', $now->toIso8601String());
                    $tenant->run($school, fn () => $notifier->send(
                        User::query()->where('role', Role::Admin->value)->where('is_active', true)->get(),
                        'data_purge_warning',
                        'Data sekolah akan dihapus '.$when->locale('id')->translatedFormat('j F Y'),
                        "Langganan berakhir {$end->locale('id')->translatedFormat('j F Y')}. Sesuai Kebijakan Privasi, data guru, siswa, nilai, dan presensi dihapus permanen {$days} hari setelahnya. Bayar tagihan untuk membuka kembali, atau ekspor data sekarang di menu Data & Privasi.",
                        '/data-privasi'));
                    $audit->log('data.purge_warning', "Peringatan penghapusan otomatis: data dihapus mulai {$when->format('d/m/Y')}", $school, null, [], 'Sistem');
                }

                continue;
            }

            if ($warned && $now->gte($due) && $now->gte($warned->copy()->addDays(self::WARN_BEFORE_DAYS))) {
                $p = $reset->preview($school);
                $this->line("{$school->subdomain}: HAPUS ".array_sum($p['rows'])." baris, {$p['files']} berkas");
                if (! $dry) {
                    rescue(function () use ($reset, $school, $audit, $days, $end) {
                        $reset->run($school, "Sistem (hapus otomatis {$days} hari)", [], false);
                        $this->put($school->fresh(), 'done_at', now()->toIso8601String());
                        $audit->log('data.purged', "Data sekolah dihapus otomatis: langganan berakhir {$end->format('d/m/Y')}, lewat {$days} hari", $school, null, [], 'Sistem');
                    }, report: true);
                }
            }
        }

        return self::SUCCESS;
    }

    /** Tanggal langganan/trial berakhir; cadangan: tanggal diblokir. */
    public static function endedAt(School $school): ?Carbon
    {
        $d = $school->active_until ?? $school->trial_ends_at ?? $school->suspended_at;

        return $d ? Carbon::parse($d) : null;
    }

    private function put(School $school, string $key, mixed $value): void
    {
        $settings = (array) ($school->fresh()->settings ?? []);
        if ($value === null) {
            unset($settings['purge'][$key]);
        } else {
            $settings['purge'][$key] = $value;
        }
        $school->forceFill(['settings' => $settings])->saveQuietly();
    }
}
