<?php

namespace App\Support;

use App\Models\School;
use Carbon\CarbonImmutable;

/**
 * Hari libur sekolah (settings.holidays). Disimpan di settings sekolah agar otomatis ikut backup & pemulihan.
 * Dipakai lewat School::isSchoolDay(): scan siswa, absen masuk kelas guru, alpa otomatis, dashboard, rekap.
 */
class Holidays
{
    public const KINDS = ['semester', 'nasional', 'sekolah'];

    public const LABELS = ['semester' => 'Libur semester', 'nasional' => 'Libur nasional', 'sekolah' => 'Libur sekolah'];

    /** Jumlah hari sekolah (menurut schoolDays, tanpa melihat libur lain) dalam rentang. */
    public static function weekdays(School $school, string $start, string $end): int
    {
        $n = 0;
        $days = $school->schoolDays();
        for ($d = CarbonImmutable::parse($start); $d->toDateString() <= $end; $d = $d->addDay()) {
            if (in_array($d->dayOfWeekIso, $days, true)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Saran libur semester dari kalender semester (Tahun Ajaran): hari setelah akhir Gasal s.d. sehari sebelum awal Genap.
     * Hari Sabtu/Minggu di ujung dilewati (mis. Gasal berakhir Sabtu 19 Des → libur mulai Senin 21 Des).
     * null bila kalender belum diisi, tidak ada jeda, atau rentang itu sudah tercatat sebagai libur.
     *
     * @return array{name:string,kind:string,start:string,end:string,school_days:int}|null
     */
    public static function suggestion(School $school): ?array
    {
        $cal = $school->semesterCalendar();
        if (! $cal) {
            return null;
        }
        $days = $school->schoolDays();
        $start = CarbonImmutable::parse($cal['gasal_end'])->addDay();
        $end = CarbonImmutable::parse($cal['genap_start'])->subDay();
        while ($start->lessThanOrEqualTo($end) && ! in_array($start->dayOfWeekIso, $days, true)) {
            $start = $start->addDay();
        }
        while ($end->greaterThanOrEqualTo($start) && ! in_array($end->dayOfWeekIso, $days, true)) {
            $end = $end->subDay();
        }
        if ($start->greaterThan($end)) {
            return null;
        }
        foreach ($school->holidays() as $h) {
            if ($h['grades'] === [] && $h['start'] <= $start->toDateString() && $h['end'] >= $end->toDateString()) {
                return null;
            }
        }
        $s = $start->toDateString();
        $e = $end->toDateString();

        return ['name' => 'Libur Semester Gasal', 'kind' => 'semester', 'start' => $s, 'end' => $e, 'school_days' => self::weekdays($school, $s, $e)];
    }
}
