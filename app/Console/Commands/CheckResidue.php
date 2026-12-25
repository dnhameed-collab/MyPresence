<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\Ops\DatabaseBackup;
use App\Services\Platform\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cek residu data lama di database. Bawaan HANYA menampilkan laporan (aman, tidak mengubah apa pun).
 *
 *   php artisan mypresence:cek-residu            → laporan saja (dry-run)
 *   php artisan mypresence:cek-residu --hapus    → backup database penuh, tanya y/n, lalu bereskan
 *
 * Yang dibereskan dengan --hapus:
 *  1. Baris yatim: kolom kunci asing (school_id, student_id, teacher_id, …) yang menunjuk baris induk yang sudah tidak ada
 *     (mis. sisa sekolah yang dihapus, atau data yang terhapus saat pemeriksaan kunci asing dimatikan).
 *     Mengikuti aturan kunci asingnya: ON DELETE CASCADE → baris dihapus; SET NULL → kolom dikosongkan; selain itu hanya dilaporkan.
 *  2. Koordinator bidang/pembina ekskul (schools.settings.info_coordinators) yang menunjuk guru yang sudah tidak ada → dikosongkan.
 *  3. Akun guru/siswa/admin tanpa sekolah (school_id kosong, bukan super-admin) → dihapus.
 * Hanya DILAPORKAN (tidak pernah dihapus otomatis): data lama yang masih bisa dibaca (laman Agenda lama, informasi bidang lama).
 * Berkas (folder sekolah terhapus, log, zip) diurus perintah terpisah: php artisan platform:bersihkan
 */
class CheckResidue extends Command
{
    protected $signature = 'mypresence:cek-residu
        {--hapus : Benar-benar membereskan (backup database penuh dibuat dulu, lalu ditanya y/n)}
        {--tanpa-backup-db : Lewati backup database penuh (tidak disarankan)}';

    protected $description = 'Laporan & pembersihan residu data lama di database (baris yatim, koordinator yatim). Bawaan: laporan saja.';

    public function handle(DatabaseBackup $backup, AuditLogger $audit): int
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->error('Perintah ini hanya untuk MySQL/MariaDB.');

            return self::FAILURE;
        }

        $fix = (bool) $this->option('hapus');
        $this->info($fix ? 'Mode BERESKAN.' : 'Mode CEK (aman) — tidak ada yang diubah. Jalankan ulang dengan --hapus untuk membereskan.');
        $this->newLine();

        $orphans = $this->orphanRows();
        $coords = $this->orphanCoordinators();
        $homeless = $this->homelessUsers();
        $legacy = $this->legacy();

        $rows = [];
        foreach ($orphans as $o) {
            $rows[] = [$o['table'].'.'.$o['column'], '→ '.$o['parent'], $o['count'], match ($o['rule']) {
                'CASCADE' => 'hapus baris', 'SET NULL' => 'kosongkan kolom', default => 'hanya laporan ('.$o['rule'].')',
            }];
        }
        foreach ($coords as $c) {
            $rows[] = ['schools.settings.info_coordinators', $c['school'], count($c['stale']), 'kosongkan: '.implode(', ', array_keys($c['stale']))];
        }
        if ($homeless) {
            $rows[] = ['users (bukan super-admin) tanpa sekolah', '—', $homeless, 'hapus akun'];
        }
        $this->line('<options=bold>Residu yang bisa dibereskan</>');
        $this->table(['Data', 'Induk / sekolah', 'Jumlah', 'Tindakan'], $rows ?: [['—', '—', 0, 'Bersih, tidak ada residu']]);

        if ($legacy) {
            $this->line('<options=bold>Data lama (hanya laporan, tidak dihapus)</>');
            $this->table(['Data', 'Jumlah', 'Keterangan'], $legacy);
        }
        $this->line('Berkas sisa (folder sekolah terhapus, log lama, zip update): php artisan platform:bersihkan');

        $actionable = collect($orphans)->whereIn('rule', ['CASCADE', 'SET NULL'])->sum('count') + collect($coords)->sum(fn ($c) => count($c['stale'])) + $homeless;
        if (! $fix || $actionable === 0) {
            return self::SUCCESS;
        }

        if ($this->input->isInteractive() && ! $this->confirm("Bereskan $actionable residu di atas? Backup database penuh dibuat dulu.", false)) {
            $this->warn('Dibatalkan. Tidak ada yang diubah.');

            return self::SUCCESS;
        }

        $db = null;
        if (! $this->option('tanpa-backup-db')) {
            $this->line('Membuat backup database penuh…');
            $db = $backup->create('Terminal (sebelum cek-residu --hapus)');
            $this->info('Backup: '.$db['name'].' (unduh di panel → Operasional; isinya database.sql)');
        }

        $done = DB::transaction(function () use ($coords, $homeless) {
            $n = 0;
            // Beberapa putaran: menghapus baris yatim bisa membuat anak-anaknya ikut yatim.
            for ($pass = 0; $pass < 6; $pass++) {
                $changed = 0;
                foreach ($this->orphanRows() as $o) {
                    $q = $this->orphanQuery($o);
                    if ($o['parent_table'] === $o['table']) {
                        // MySQL menolak DELETE/UPDATE yang subquery-nya membaca tabel yang sama: kumpulkan nilainya dulu.
                        $q = DB::table($o['table'])->whereIn($o['column'], $q->distinct()->pluck($o['column'])->all());
                    }
                    $changed += match ($o['rule']) {
                        'CASCADE' => $q->delete(),
                        'SET NULL' => $q->update([$o['column'] => null]),
                        default => 0,
                    };
                }
                $n += $changed;
                if ($changed === 0) {
                    break;
                }
            }
            foreach ($coords as $c) {
                $school = School::query()->withoutGlobalScopes()->find($c['id']);
                $settings = (array) $school->settings;
                $settings['info_coordinators'] = array_diff_key((array) ($settings['info_coordinators'] ?? []), $c['stale']);
                $school->forceFill(['settings' => $settings])->save();
                $n += count($c['stale']);
            }
            if ($homeless) {
                $n += $this->homelessQuery()->delete();
            }

            return $n;
        });

        $audit->log('platform.residue_cleaned', "Residu data dibereskan: $done baris/isian".($db ? " · backup {$db['name']}" : ''), null, null, ['db_backup' => $db['name'] ?? null], 'Terminal');
        $this->info("Selesai: $done baris/isian dibereskan.");

        return self::SUCCESS;
    }

    /** Semua kunci asing di database ini yang punya baris yatim. */
    private function orphanRows(): array
    {
        $fks = DB::select('SELECT k.TABLE_NAME t, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME p, k.REFERENCED_COLUMN_NAME pc, r.DELETE_RULE rule
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
            ORDER BY k.TABLE_NAME, k.COLUMN_NAME');
        $out = [];
        foreach ($fks as $fk) {
            $o = ['table' => $fk->t, 'column' => $fk->c, 'parent' => $fk->p.'.'.$fk->pc, 'parent_table' => $fk->p, 'parent_column' => $fk->pc, 'rule' => strtoupper($fk->rule)];
            $n = $this->orphanQuery($o)->count();
            if ($n) {
                $out[] = $o + ['count' => $n];
            }
        }

        return $out;
    }

    private function orphanQuery(array $o): \Illuminate\Database\Query\Builder
    {
        return DB::table($o['table'])->whereNotNull($o['column'])
            ->whereNotExists(fn ($q) => $q->from($o['parent_table'].' as parent_x')->whereColumn('parent_x.'.$o['parent_column'], $o['table'].'.'.$o['column']));
    }

    /** Koordinator/pembina yang menunjuk guru yang sudah tidak ada di sekolah itu. */
    private function orphanCoordinators(): array
    {
        $out = [];
        foreach (School::query()->withoutGlobalScopes()->get() as $school) {
            $map = array_filter((array) ($school->settings['info_coordinators'] ?? []));
            if (! $map) {
                continue;
            }
            $alive = DB::table('teachers')->where('school_id', $school->id)->whereIn('id', array_map('intval', $map))->pluck('id')->flip();
            $stale = array_filter($map, fn ($id) => ! isset($alive[(int) $id]));
            if ($stale) {
                $out[] = ['id' => $school->id, 'school' => $school->subdomain, 'stale' => $stale];
            }
        }

        return $out;
    }

    private function homelessQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('users')->whereNull('school_id')->whereIn('role', ['admin', 'teacher', 'student']);
    }

    private function homelessUsers(): int
    {
        return Schema::hasColumn('users', 'role') ? $this->homelessQuery()->count() : 0;
    }

    /** Data lama yang masih tersimpan tapi tidak lagi ditampilkan/ditulisi. Hanya dilaporkan. */
    private function legacy(): array
    {
        $out = [];
        if (Schema::hasTable('agenda_pages') && ($n = DB::table('agenda_pages')->count())) {
            $out[] = ['agenda_pages (laman Agenda lama)', $n, 'tidak tampil lagi di portal; ikut terhapus bila sekolahnya di-reset'];
        }
        if (Schema::hasTable('announcements') && ($n = DB::table('announcements')->whereIn('category', ['umum', 'creo', 'literasi'])->count())) {
            $out[] = ['announcements bidang umum/creo/literasi', $n, 'informasi bidang lama, masih bisa dibaca'];
        }

        return $out;
    }
}
