<?php

namespace App\Console\Commands;

use App\Services\Ops\OffsiteBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class OffsiteBackupCommand extends Command
{
    protected $signature = 'backup:offsite {--cek : Uji kunci akses & bucket} {--sinkron : Samakan semua folder backup sekarang}';

    protected $description = 'Cek atau sinkronkan salinan backup di penyimpanan luar server (S3-compatible)';

    public function handle(): int
    {
        if ($this->option('cek')) {
            $r = OffsiteBackup::check();
            $r['ok'] ? $this->info($r['message']) : $this->error($r['message']);

            return $r['ok'] ? self::SUCCESS : self::FAILURE;
        }
        if (! OffsiteBackup::enabled()) {
            $this->error('BACKUP_OFFSITE_DISK belum diisi di .env.');

            return self::FAILURE;
        }
        $dirs = collect(Storage::disk(config('tenancy.backup_disk', 'local'))->directories('backups'))->values();
        $fail = 0;
        foreach ($dirs as $dir) {
            $r = OffsiteBackup::sync($dir);
            $this->line("{$dir}: +{$r['uploaded']} diunggah, -{$r['deleted']} dihapus".($r['error'] ? "  GAGAL: {$r['error']}" : ''));
            $fail += $r['error'] ? 1 : 0;
        }

        return $fail ? self::FAILURE : self::SUCCESS;
    }
}
