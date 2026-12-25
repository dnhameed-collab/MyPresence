<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Merapikan Jam KBM lama yang ikut menomori sesi pagi sebagai jam pelajaran.
 *
 * Contoh data live: Apel Pagi (06:45) dan Pembiasaan (07:15) tersimpan sebagai jam pelajaran, sehingga jam ke-1
 * jatuh di apel, padahal keterangan baris berikutnya "1, 2, … 10" (= Jam Pembelajaran 1–10). Bila deretan jam
 * pelajaran yang labelnya berurutan 1, 2, 3, … sampai akhir didahului jam pelajaran lain, baris pendahulu itu
 * dijadikan sesi non-pelajaran (Apel Pagi, Pembiasaan) sehingga jam ke-N = Jam Pembelajaran N.
 * Isi jadwal tidak diubah: jadwal sudah memakai nomor Jam Pembelajaran.
 */
class JamKbmNumbering
{
    /** @return int jumlah baris yang dijadikan sesi non-pelajaran */
    public static function fix(): int
    {
        if (! Schema::hasTable('lesson_periods')) {
            return 0;
        }
        $fixed = 0;
        $groups = DB::table('lesson_periods')->orderBy('sort')->orderBy('starts_at')->get()
            ->groupBy(fn ($p) => $p->school_id.'|'.($p->day ?? ''));

        foreach ($groups as $rows) {
            $lessons = $rows->where('is_break', false)->values();
            $start = self::numberedTail($lessons->pluck('label')->all());
            if ($start < 1) {
                continue;
            }
            $before = $lessons->slice(0, $start)->values();
            $names = match ($before->count()) {
                1 => ['Apel Pagi'],
                2 => ['Apel Pagi', 'Pembiasaan'],
                default => [],
            };
            foreach ($before as $i => $p) {
                $label = trim((string) $p->label);
                $name = $label !== '' && ! preg_match('/^\d{1,2}$/', $label) ? $label : ($names[$i] ?? 'Kegiatan pagi');
                DB::table('lesson_periods')->where('id', $p->id)->update(['is_break' => true, 'label' => mb_substr($name, 0, 32), 'updated_at' => now()]);
                $fixed++;
            }
        }

        return $fixed;
    }

    /**
     * Indeks awal deretan label 1, 2, 3, … yang berlanjut sampai jam pelajaran terakhir (minimal 2 baris).
     * 0 = sudah benar / tidak dikenali; > 0 = ada jam pelajaran "palsu" di depannya.
     *
     * @param  list<?string>  $labels
     */
    public static function numberedTail(array $labels): int
    {
        $n = count($labels);
        for ($k = 1; $k < $n - 1; $k++) {
            $ok = true;
            for ($j = $k; $j < $n; $j++) {
                if (trim((string) $labels[$j]) !== (string) ($j - $k + 1)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return $k;
            }
        }

        return 0;
    }
}
