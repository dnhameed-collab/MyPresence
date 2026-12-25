<?php

namespace App\Services\Platform;

use App\Models\School;
use App\Services\Ops\DatabaseBackup;
use App\Tenancy\TenantFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * "Reset pabrik" data satu sekolah (mis. selesai tahap piloting). Hanya baris dengan school_id sekolah itu yang disentuh.
 *
 * SELALU DISIMPAN (pengaturan dari super-admin & admin):
 *   - baris `schools` (nama, subdomain, logo, paket, menu, tema, zona waktu, tahun ajaran & semester, master rapor/mapel
 *     per tingkat di settings.leger, batas presensi, jaringan WiFi, denah), tagihan & pembayaran (invoices, payment_events)
 *   - akun ADMIN sekolah (+ HP terdaftar, passkey, push), jam pelajaran (lesson_periods), ruang denah (school_rooms)
 *   - backup sekolah lama
 * BISA DISIMPAN (opsi $keep): guru (akun + data guru), kelas, siswa (akun + biodata + riwayat kelas; otomatis menyimpan kelas),
 *   ekskul (daftar/master ekskul saja; anggota, pertemuan, presensi & nilai ekskul tetap dihapus).
 * DIHAPUS: semua yang lain — jadwal, presensi, jurnal, tugas, nilai, CBT, informasi, agenda, pembiasaan, MP-Library, leger,
 *   kas kelas, impor/ekspor, notifikasi, log audit, arsip tahun ajaran — beserta berkas unggahannya.
 *
 * Sebelum menghapus dibuat DUA cadangan: backup sekolah (pulihkan: php artisan school:restore {subdomain} {nama})
 * dan backup database penuh (db-*.zip, berisi database.sql — sama dengan hasil mysqldump).
 */
class SchoolReset
{
    /** Tabel sekolah yang TIDAK pernah dikosongkan (pengaturan). */
    public const KEEP_TABLES = ['lesson_periods', 'school_rooms'];

    /** Kelompok data yang boleh dipertahankan → tabelnya. */
    public const GROUPS = [
        'guru' => ['teachers'],
        'kelas' => ['classrooms'],
        'siswa' => ['students', 'student_profiles', 'student_enrollments'],
        'ekskul' => ['extracurriculars'],
    ];

    private const GROUP_ROLES = ['guru' => 'teacher', 'siswa' => 'student'];

    /** Tabel yang barisnya milik akun tertentu: ikut disimpan untuk akun yang disimpan. */
    private const USER_OWNED = ['user_devices', 'legal_acceptances'];

    public function __construct(private SchoolBackup $backup, private AuditLogger $audit, private DatabaseBackup $dbBackup) {}

    /**
     * @param  list<string>  $keep  kelompok dari GROUPS
     * @return list<string> kelompok yang sudah dirapikan (siswa ⇒ kelas)
     */
    public static function normalizeKeep(array $keep): array
    {
        $keep = array_values(array_unique(array_filter(array_map(fn ($k) => strtolower(trim((string) $k)), $keep))));
        foreach ($keep as $k) {
            if (! isset(self::GROUPS[$k])) {
                throw new InvalidArgumentException("Pilihan simpan tidak dikenal: {$k}. Pilihan: ".implode(', ', array_keys(self::GROUPS)).'.');
            }
        }
        if (in_array('siswa', $keep, true) && ! in_array('kelas', $keep, true)) {
            $keep[] = 'kelas'; // siswa tanpa kelas akan kehilangan rombelnya
        }
        sort($keep);

        return $keep;
    }

    /** Ringkasan yang akan dihapus & disimpan (tanpa mengubah apa pun). */
    public function preview(School $school, array $keep = []): array
    {
        $keep = self::normalizeKeep($keep);
        $kept = $this->keptUserIds($school, $keep);
        $rows = [];
        foreach ($this->clearTables($keep) as $t) {
            $n = $this->scoped($t, $school, $kept)->count();
            if ($n) {
                $rows[$t] = $n;
            }
        }
        $keptTables = array_merge(self::KEEP_TABLES, ...array_map(fn ($g) => self::GROUPS[$g], $keep));
        [$del, $keepFiles] = $this->filePlan($school, $kept);

        return [
            'keep' => $keep,
            'rows' => $rows,
            'files' => count($del),
            'kept_files' => count($keepFiles),
            'admins' => count($this->adminIds($school)),
            'kept_users' => count($kept),
            'kept' => collect($keptTables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->where('school_id', $school->id)->count()])->all()
                + ['invoices' => DB::table('invoices')->where('school_id', $school->id)->count()],
        ];
    }

    /** @param  bool  $fullDbBackup  buat juga backup database penuh (MySQL) sebelum menghapus */
    public function run(School $school, string $by, array $keep = [], bool $fullDbBackup = true): array
    {
        $keep = self::normalizeKeep($keep);
        $db = $fullDbBackup ? $this->dbBackup->create($by.' (sebelum reset data '.$school->subdomain.')') : null;
        $bk = $this->backup->create($school, $by.' (sebelum reset data)');
        $kept = $this->keptUserIds($school, $keep);
        $gone = DB::table('users')->where('school_id', $school->id)->whereNotIn('id', $kept)->pluck('id')->all();
        $summary = $this->preview($school, $keep)['rows'];
        [$del] = $this->filePlan($school, $kept);

        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use ($school, $keep, $kept, $gone) {
                foreach (array_reverse($this->clearTables($keep)) as $t) {
                    $this->scoped($t, $school, $kept)->delete();
                }
                // FK dimatikan → ON DELETE SET NULL tidak berjalan; rapikan rujukan ke data yang sudah dihapus secara manual.
                if (! in_array('guru', $keep, true)) {
                    if (in_array('kelas', $keep, true)) {
                        DB::table('classrooms')->where('school_id', $school->id)->update(['homeroom_teacher_id' => null]);
                    }
                    if (in_array('ekskul', $keep, true)) {
                        DB::table('extracurriculars')->where('school_id', $school->id)->update(['teacher_id' => null, 'teacher_assigned_at' => null]);
                    }
                }
                if (! in_array('kelas', $keep, true)) {
                    DB::table('school_rooms')->where('school_id', $school->id)->update(['classroom_id' => null]);
                }
                // Token bantuan/reset password sekolah ini; langganan push, passkey & sesi milik akun yang dihapus.
                foreach (['impersonation_tokens', 'password_reset_requests'] as $t) {
                    DB::table($t)->where('school_id', $school->id)->delete();
                }
                foreach (['push_subscriptions', 'webauthn_credentials', 'sessions'] as $t) {
                    if (Schema::hasTable($t) && Schema::hasColumn($t, 'user_id')) {
                        foreach (array_chunk($gone, 500) as $ids) {
                            DB::table($t)->whereIn('user_id', $ids)->delete();
                        }
                    }
                }
                // Koordinator bidang/pembiasaan menunjuk guru: kosongkan bila guru ikut dihapus.
                if (! in_array('guru', $keep, true)) {
                    $settings = (array) ($school->fresh()->settings ?? []);
                    unset($settings['info_coordinators']);
                    DB::table('schools')->where('id', $school->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $disk = Storage::disk(TenantFiles::diskName());
        foreach (array_chunk($del, 200) as $chunk) {
            $disk->delete($chunk);
        }

        $total = array_sum($summary);
        $this->audit->log('school.reset', "Reset data sekolah: $total baris & ".count($del).' berkas dihapus oleh '.$by
            .'. Disimpan: '.($keep ? implode(', ', $keep) : '-').'. Backup: '.$bk['name'].($db ? ' + '.$db['name'] : ''),
            $school, null, ['rows' => $summary, 'keep' => $keep, 'backup' => $bk['name'], 'db_backup' => $db['name'] ?? null], $by);

        return ['rows' => $summary, 'files' => count($del), 'backup' => $bk['name'], 'db_backup' => $db['name'] ?? null, 'keep' => $keep];
    }

    /** @return list<string> tabel yang dikosongkan, urut induk dulu (dihapus terbalik) */
    private function clearTables(array $keep): array
    {
        $skip = array_merge(self::KEEP_TABLES, ...array_map(fn ($g) => self::GROUPS[$g], $keep));

        return array_values(array_filter(SchoolBackup::TABLES, fn ($t) => ! in_array($t, $skip, true)));
    }

    private function scoped(string $t, School $school, array $keptUsers)
    {
        $q = DB::table($t)->where('school_id', $school->id);
        if ($t === 'users') {
            $q->whereNotIn('id', $keptUsers);
        } elseif (in_array($t, self::USER_OWNED, true) && Schema::hasColumn($t, 'user_id')) {
            $q->where(fn ($w) => $w->whereNotIn('user_id', $keptUsers)->orWhereNull('user_id'));
        }

        return $q;
    }

    /** @return list<int> id akun admin sekolah (selalu dipertahankan) */
    private function adminIds(School $school): array
    {
        return DB::table('users')->where('school_id', $school->id)->where('role', 'admin')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return list<int> admin + akun guru/siswa yang kelompoknya disimpan */
    private function keptUserIds(School $school, array $keep): array
    {
        $roles = ['admin'];
        foreach (self::GROUP_ROLES as $g => $role) {
            if (in_array($g, $keep, true)) {
                $roles[] = $role;
            }
        }

        return DB::table('users')->where('school_id', $school->id)->whereIn('role', $roles)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Berkas yang dihapus = semua berkas sekolah, kecuali logo, gambar denah, dan foto akun yang disimpan.
     *
     * @return array{0:list<string>,1:list<string>}
     */
    private function filePlan(School $school, array $keptUsers): array
    {
        $keep = array_filter([$school->logo_path, ((array) ($school->settings['denah_image'] ?? []))['path'] ?? null]);
        foreach (array_chunk($keptUsers, 500) as $ids) {
            $keep = array_merge($keep, DB::table('users')->whereIn('id', $ids)->whereNotNull('photo_path')->pluck('photo_path')->all());
        }
        $keep = array_flip(array_values(array_unique(array_filter($keep, 'is_string'))));
        $all = Storage::disk(TenantFiles::diskName())->allFiles('school_'.$school->id);

        $del = [];
        $kept = [];
        foreach ($all as $f) {
            isset($keep[$f]) ? $kept[] = $f : $del[] = $f;
        }

        return [$del, $kept];
    }
}
