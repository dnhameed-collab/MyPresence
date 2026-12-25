<?php

namespace App\Services\Ops;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Salinan backup di luar server (S3-compatible, mis. object storage di Indonesia).
 * Aktif bila BACKUP_OFFSITE_DISK diisi (bawaan: kosong = mati).
 * Isi folder di disk offsite dibuat SAMA dengan folder backup lokal: berkas baru diunggah, berkas yang sudah
 * dirotasi/dihapus di lokal ikut dihapus di offsite. Jadi masa simpan offsite = BACKUP_KEEP, sama dengan lokal.
 * Kegagalan offsite tidak pernah menggagalkan backup lokal.
 */
class OffsiteBackup
{
    public static function enabled(): bool
    {
        return (string) config('tenancy.backup_offsite_disk') !== '';
    }

    private static function local()
    {
        return Storage::disk(config('tenancy.backup_disk', 'local'));
    }

    private static function remote()
    {
        return Storage::disk((string) config('tenancy.backup_offsite_disk'));
    }

    /** @return array{uploaded:int,deleted:int,error:?string} */
    public static function sync(string $dir): array
    {
        $out = ['uploaded' => 0, 'deleted' => 0, 'error' => null];
        if (! self::enabled()) {
            return $out;
        }
        try {
            $local = collect(self::local()->files($dir))->filter(fn ($f) => str_ends_with($f, '.zip'))->values();
            $remote = collect(self::remote()->files($dir))->filter(fn ($f) => str_ends_with($f, '.zip'))->values();
            foreach ($local->diff($remote) as $f) {
                $stream = self::local()->readStream($f);
                if (! $stream || ! self::remote()->writeStream($f, $stream)) {
                    throw new \RuntimeException("Gagal mengunggah {$f}");
                }
                is_resource($stream) && fclose($stream);
                $out['uploaded']++;
            }
            foreach ($remote->diff($local) as $f) {
                self::remote()->delete($f);
                $out['deleted']++;
            }
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            Log::error('Backup offsite gagal untuk '.$dir.': '.$e->getMessage());
        }

        return $out;
    }

    /** Uji kredensial: tulis, baca, hapus berkas kecil. */
    public static function check(): array
    {
        if (! self::enabled()) {
            return ['ok' => false, 'message' => 'BACKUP_OFFSITE_DISK belum diisi di .env.'];
        }
        $path = 'backups/.cek-'.bin2hex(random_bytes(4)).'.txt';
        try {
            $ok = self::remote()->put($path, 'mypresence '.now()->toIso8601String());
            $read = $ok ? self::remote()->get($path) : null;
            self::remote()->delete($path);

            return $read ? ['ok' => true, 'message' => 'Tulis, baca, dan hapus di penyimpanan offsite berhasil.']
                : ['ok' => false, 'message' => 'Tidak bisa menulis atau membaca berkas uji. Cek bucket, endpoint, dan kunci akses.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
