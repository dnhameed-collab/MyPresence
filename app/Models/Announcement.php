<?php

namespace App\Models;

use App\Support\Ekskul;
use App\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Announcement extends Model
{
    use BelongsToSchool;

    public const AUDIENCES = ['semua' => 'Guru dan siswa', 'guru' => 'Guru', 'siswa' => 'Siswa'];

    /**
     * Bidang informasi yang ditawarkan: Kepegawaian, Kesiswaan, Kurikulum, Humas, Sarpras.
     * Tiap ekskul (App\Support\Ekskul) ditulis guru pembinanya dari menu Ekstrakurikuler.
     * 'creo', 'literasi' (program Pembiasaan lama) & 'umum' hanya agar data lama tetap berlabel; tidak bisa ditulisi lagi.
     * Semua bidang boleh melampirkan satu gambar JPG/PNG (tampil di dashboard); PDF hanya Sarpras (mis. denah ruang kelas).
     */
    public const CATEGORIES = ['kepegawaian' => 'Kepegawaian', 'kesiswaan' => 'Kesiswaan', 'kurikulum' => 'Kurikulum', 'humas' => 'Humas', 'sarpras' => 'Sarpras',
        ...Ekskul::LABELS, 'creo' => 'Pembiasaan CREO', 'literasi' => 'Pembiasaan Literasi', 'umum' => 'Umum'];

    /** Bidang yang tampil di menu Informasi. Hanya guru koordinator bidang itu yang menulis; yang lain membaca. */
    public const INFO_CATEGORIES = ['kepegawaian', 'kesiswaan', 'kurikulum', 'humas', 'sarpras'];

    /** Bidang yang boleh ditulisi informasi baru: menu Informasi + kolom informasi tiap ekskul di menu Ekstrakurikuler. */
    public const WRITABLE = ['kepegawaian', 'kesiswaan', 'kurikulum', 'humas', 'sarpras', ...Ekskul::KEYS];

    /** Semua bidang yang punya koordinator/pembina (guru pilihan admin), disimpan di schools.settings.info_coordinators. */
    public const COORDINATED = ['kepegawaian', 'kesiswaan', 'kurikulum', 'humas', 'sarpras', ...Ekskul::KEYS];

    /** id guru koordinator sebuah bidang (null bila belum dipilih admin). */
    public static function coordinatorId(string $category): ?int
    {
        $id = (int) (((array) (app(\App\Tenancy\TenantContext::class)->get()?->settings['info_coordinators'] ?? []))[$category] ?? 0);

        return $id ?: null;
    }

    /** Bidang yang dikoordinasi seorang guru. */
    public static function coordinatedBy(?int $teacherId): array
    {
        if (! $teacherId) {
            return [];
        }

        $map = (array) (app(\App\Tenancy\TenantContext::class)->get()?->settings['info_coordinators'] ?? []);

        // Urutan baku bidang (COORDINATED), bukan urutan admin menunjuk koordinator.
        return array_values(array_filter(self::COORDINATED, fn ($cat) => (int) ($map[$cat] ?? 0) === $teacherId));
    }

    /** Bidang khusus guru & tenaga kependidikan: tidak pernah tampil di portal siswa (tujuan selalu "Guru"). */
    public const STAFF_ONLY = ['kepegawaian'];

    /** Bidang yang boleh melampirkan PDF (bidang lain: gambar JPG/PNG saja). */
    public const FILE_CATEGORIES = ['sarpras'];

    protected $fillable = ['title', 'body', 'audience', 'category', 'file_path', 'file_name', 'file_type', 'created_by'];

    /** Judul pemberitahuan lonceng saat informasi ini dikirim (Notifier memotong 160 karakter). */
    public function notificationTitle(): string
    {
        return mb_substr('Informasi '.(self::CATEGORIES[$this->category ?: 'umum'] ?? 'Umum').': '.$this->title, 0, 160);
    }

    /** Tujuan pemberitahuan lonceng; memuat id informasi (info=ID, selalu di akhir) agar bisa ikut dihapus/diperbarui. */
    public static function notificationUrl(string $category, int $id): string
    {
        return (Ekskul::has($category) ? '#/pembiasaan?k='.$category.'&' : '#/dash?').'info='.$id;
    }

    /** Pemberitahuan lonceng milik informasi ini (baru: lewat info=ID; lama tanpa ID: judul sama & dikirim ±10 menit setelah informasi dibuat). */
    public function notifications(): \Illuminate\Database\Query\Builder
    {
        $at = $this->created_at ?? now();

        return DB::table('user_notifications')->where('school_id', $this->school_id)->where('type', 'announcement')
            ->where(fn ($q) => $q->where('url', 'like', '%info='.$this->id)
                ->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNull('url')->orWhere('url', 'not like', '%info=%'))
                    ->where('title', $this->notificationTitle())
                    ->whereBetween('created_at', [$at->copy()->subMinute(), $at->copy()->addMinutes(10)])));
    }

    /**
     * Sapu pemberitahuan "Informasi …" yang informasinya sudah dihapus (sisa sebelum perbaikan 14 Des 2026).
     * Lama (tanpa info=ID) dianggap yatim bila TIDAK ada informasi dengan judul yang sama dan TIDAK ada informasi yang dibuat
     * ±10 menit sebelum pemberitahuan itu (informasi yang sudah diedit judulnya tetap aman).
     */
    public static function purgeOrphanNotifications(?int $schoolId = null): int
    {
        $deleted = 0;
        $schools = $schoolId ? [$schoolId] : DB::table('user_notifications')->where('type', 'announcement')->distinct()->pluck('school_id')->all();
        foreach ($schools as $sid) {
            $anns = DB::table('announcements')->where('school_id', $sid)->get(['id', 'title', 'category', 'created_at']);
            $ids = $anns->pluck('id')->flip();
            $titles = $anns->map(fn ($a) => mb_substr('Informasi '.(self::CATEGORIES[$a->category ?: 'umum'] ?? 'Umum').': '.$a->title, 0, 160))->flip();
            $times = $anns->map(fn ($a) => $a->created_at ? strtotime($a->created_at) : null)->filter()->values();
            $orphan = [];
            DB::table('user_notifications')->where('school_id', $sid)->where('type', 'announcement')->orderBy('id')
                ->select(['id', 'title', 'url', 'created_at'])->chunkById(1000, function ($rows) use (&$orphan, $ids, $titles, $times) {
                    foreach ($rows as $n) {
                        if ($n->url && preg_match('/[?&]info=(\d+)$/', $n->url, $m)) {
                            $gone = ! $ids->has((int) $m[1]);
                        } else {
                            $t = $n->created_at ? strtotime($n->created_at) : 0;
                            $gone = ! $titles->has($n->title) && ! $times->contains(fn ($a) => $a >= $t - 600 && $a <= $t + 60);
                        }
                        if ($gone) {
                            $orphan[] = $n->id;
                        }
                    }
                });
            foreach (array_chunk($orphan, 1000) as $chunk) {
                $deleted += DB::table('user_notifications')->whereIn('id', $chunk)->delete();
            }
        }

        return $deleted;
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
