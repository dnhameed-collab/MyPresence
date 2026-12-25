<?php

namespace App\Services\Import;

use App\Models\LessonPeriod;
use App\Models\Schedule;
use App\Services\Timetable;

/**
 * Jam KBM dari Excel (FORMAT_JAM_KBM.xlsx): kolom SESI | MULAI | SELESAI | KETERANGAN. Mengganti seluruh tabel Jam KBM.
 *
 * - Baris dengan SESI berupa angka (atau keterangan "Jam Pembelajaran N") = jam pelajaran ke-N.
 * - Baris tanpa nomor sesi, mis. "Apel Pagi", "Pembiasaan", "Istirahat" = sesi non-pelajaran: tampil di tabel Jam KBM
 *   tetapi tidak dihitung sebagai jam ke-N (jam ke-1 tetap jam pembelajaran pertama).
 * - Satu sheet per pola hari. Judul di atas header (atau nama sheet) menentukan harinya: "SENIN - KAMIS" / tanpa hari
 *   = jam umum; sheet yang menyebut SATU hari saja (mis. "JUMAT") = jam khusus hari itu. File satu sheet selalu jam umum.
 */
class LessonPeriodImport
{
    use ImportHelpers;

    private const REQUIRED = ['start' => '/^(MULAI|JAM MULAI|WAKTU MULAI|START|DARI)$/', 'end' => '/^(SELESAI|JAM SELESAI|WAKTU SELESAI|END|SAMPAI)$/'];

    private const OPTIONAL = ['label' => '/^(SESI|JAM KE-?|JAM|NO\.?|URUTAN|JENIS)$/', 'kind' => '/^(ISTIRAHAT|JENIS WAKTU|KETERANGAN|KET\.?)$/'];

    private const DAY_WORDS = ['SENIN' => 1, 'SELASA' => 2, 'RABU' => 3, 'KAMIS' => 4, 'JUMAT' => 5, "JUM'AT" => 5, 'SABTU' => 6, 'MINGGU' => 7];

    /** @return array{sets:list<array{day:?int,title:string,rows:list<array>}>,errors:list<string>,warnings:list<string>} */
    public function rows(array $sheets): array
    {
        $out = ['sets' => [], 'errors' => [], 'warnings' => []];
        $found = [];

        foreach ($sheets as $name => $rows) {
            if ($h = $this->findHeader($rows, self::REQUIRED, self::OPTIONAL)) {
                $found[] = [(string) $name, $rows, $h];
            }
        }

        $multi = count($found) > 1;
        foreach ($found as [$name, $rows, [$hi, $c]]) {
            $days = $this->daysIn($name.' '.$this->titleText(array_slice($rows, 0, $hi)));
            $day = $multi && count($days) === 1 ? $days[0] : null;
            $title = $day ? Timetable::DAYS[$day] : ($days ? Timetable::dayRange($days) : 'Semua hari');

            if (collect($out['sets'])->contains(fn ($s) => $s['day'] === $day)) {
                $out['warnings'][] = 'Sheet "'.$name.'" dilewati: jam KBM '.($day ? 'hari '.$title : 'umum').' sudah diambil dari sheet sebelumnya.';

                continue;
            }

            $set = ['day' => $day, 'title' => $title, 'rows' => []];
            $n = 0;
            foreach (array_slice($rows, $hi + 1) as $row) {
                $start = $this->time($row[$c['start']] ?? null);
                $end = $this->time($row[$c['end']] ?? null);
                if (! $start || ! $end) {
                    continue;
                }
                $sesi = $this->cellText($row, $c['label'] ?? null);
                $ket = $this->cellText($row, $c['kind'] ?? null);
                $isBreakWord = (bool) preg_match('/istirahat|break|ishoma/i', $sesi.' '.$ket);
                $lessonNo = preg_replace('/^jam\s*(ke[- ]?)?/i', '', $sesi);
                $isLesson = ! $isBreakWord && (
                    preg_match('/^\d{1,2}$/', $lessonNo)
                    || preg_match('/\bjam\s*(pembelajaran|pelajaran|ke|kbm)\b|^jp\s*\d/i', $ket)
                    || ($sesi === '' && $ket === '')
                );

                if ($isLesson) {
                    $n++;
                    $set['rows'][] = ['label' => preg_match('/^\d{1,2}$/', $lessonNo) ? $lessonNo : (string) $n, 'starts_at' => $start, 'ends_at' => $end, 'is_break' => false, 'day' => $day];
                } else {
                    $label = $ket !== '' && ! ($isBreakWord && ! preg_match('/istirahat|ishoma/i', $ket)) ? $ket : ($isBreakWord ? 'Istirahat' : ($sesi !== '' ? $sesi : 'Istirahat'));
                    $set['rows'][] = ['label' => mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1), 'starts_at' => $start, 'ends_at' => $end, 'is_break' => true, 'day' => $day];
                }
            }

            $where = $multi ? ' ('.$title.')' : '';
            foreach ($set['rows'] as $i => $r) {
                if ($r['starts_at'] >= $r['ends_at']) {
                    $out['errors'][] = 'Baris ke-'.($i + 1)."$where: jam selesai ({$r['ends_at']}) harus setelah jam mulai ({$r['starts_at']}).";
                }
                if ($i > 0 && $r['starts_at'] < $set['rows'][$i - 1]['ends_at']) {
                    $out['errors'][] = 'Baris ke-'.($i + 1)."$where: bertabrakan dengan sesi sebelumnya ({$set['rows'][$i - 1]['ends_at']}).";
                }
            }
            array_push($out['errors'], ...$this->tooLong($set['rows'], ['label' => ['Nama sesi', 32]]));
            if ($set['rows'] && ! collect($set['rows'])->where('is_break', false)->count()) {
                $out['errors'][] = "Tidak ada jam pelajaran$where. Isi kolom SESI dengan nomor jam (1, 2, 3, …).";
            }
            if ($set['rows']) {
                $out['sets'][] = $set;
            }
        }

        // Jam umum berlaku untuk hari selain hari khusus: perjelas judulnya (mis. "Senin–Kamis").
        $special = collect($out['sets'])->pluck('day')->filter()->values()->all();
        foreach ($out['sets'] as &$s) {
            if ($s['day'] === null && $special && $s['title'] === 'Semua hari') {
                $s['title'] = Timetable::dayRange(array_values(array_diff([1, 2, 3, 4, 5], $special)));
            }
        }
        unset($s);

        if (! $out['sets'] && ! $out['errors']) {
            $out['errors'][] = 'Kolom Mulai dan Selesai tidak ditemukan atau tidak ada baris jam yang valid.';
        }

        return $out;
    }

    public function preview(array $sheets): array
    {
        $r = $this->rows($sheets);
        $multi = count($r['sets']) > 1;
        $stats = [];
        $sample = [];
        $warnings = $r['warnings'];

        foreach ($r['sets'] as $set) {
            $rows = collect($set['rows']);
            $suffix = $multi ? ' · '.$set['title'] : '';
            $stats['Jam pelajaran'.$suffix] = $rows->where('is_break', false)->count();
            $other = $rows->where('is_break', true);
            $stats[($other->every(fn ($x) => $x['label'] === 'Istirahat') ? 'Istirahat' : 'Apel / pembiasaan / istirahat').$suffix] = $other->count();
            foreach ($set['rows'] as $x) {
                $sample[] = [$set['title'], $x['is_break'] ? $x['label'] : 'Jam ke-'.$x['label'], $x['starts_at'], $x['ends_at']];
            }
            if ($set['day']) {
                $used = (int) Schedule::query()->where('day', $set['day'])->selectRaw('max(period_start + period_count - 1) as m')->value('m');
                $have = $rows->where('is_break', false)->count();
                if ($used > $have) {
                    $warnings[] = "Jadwal hari {$set['title']} sekarang memakai sampai jam ke-$used, sedangkan Jam KBM {$set['title']} hanya $have jam. Blok setelah jam ke-$have tidak punya jam mulai/selesai sampai jadwalnya diperbarui.";
                }
            }
        }
        $warnings[] = 'Tabel Jam KBM yang aktif sekarang ('.LessonPeriod::count().' sesi) akan diganti seluruhnya. Batas presensi & jendela scan mengikuti tabel baru'
            .($multi ? ', termasuk jam khusus per hari.' : '.');

        return [
            'ok' => $r['errors'] === [],
            'errors' => $r['errors'],
            'warnings' => $warnings,
            'stats' => $stats,
            'columns' => ['Berlaku', 'Sesi', 'Mulai', 'Selesai'],
            'sample' => $sample,
        ];
    }

    public function apply(array $sheets): array
    {
        $sets = $this->rows($sheets)['sets'];
        LessonPeriod::query()->delete();
        $sort = 0;
        $result = [];
        foreach ($sets as $set) {
            foreach ($set['rows'] as $r) {
                LessonPeriod::create($r + ['sort' => ++$sort]);
            }
            $result['Sesi Jam KBM'.(count($sets) > 1 ? ' · '.$set['title'] : '')] = count($set['rows']);
        }

        return ['result' => $result, 'credentials' => []];
    }

    /** Isi sel sebagai teks (angka 8 → "8"). */
    private function cellText(array $row, ?int $col): string
    {
        if ($col === null || ! array_key_exists($col, $row)) {
            return '';
        }
        $v = $row[$col];
        if (is_int($v) || (is_float($v) && floor($v) == $v)) {
            return (string) (int) $v;
        }

        return is_string($v) ? trim(preg_replace('/\s+/', ' ', $v)) : '';
    }

    /** Teks judul di atas header (mis. "JAM KBM", "SENIN - KAMIS"). */
    private function titleText(array $rows): string
    {
        return collect($rows)->flatten()->filter(fn ($v) => is_string($v))->implode(' ');
    }

    /** Hari yang disebut dalam teks; "SENIN - KAMIS" / "SENIN s.d. KAMIS" = rentang. @return list<int> */
    private function daysIn(string $text): array
    {
        $t = strtoupper($text);
        $alt = implode('|', array_map(fn ($w) => preg_quote($w, '/'), array_keys(self::DAY_WORDS)));
        if (preg_match('/\b('.$alt.')\s*(?:-|–|—|S\.?\s*D\.?|SAMPAI|HINGGA)\s*('.$alt.')\b/u', $t, $m)) {
            return range(self::DAY_WORDS[$m[1]], max(self::DAY_WORDS[$m[1]], self::DAY_WORDS[$m[2]]));
        }
        preg_match_all('/\b('.$alt.')\b/u', $t, $m);

        return array_values(array_unique(array_map(fn ($w) => self::DAY_WORDS[$w], $m[1])));
    }
}
