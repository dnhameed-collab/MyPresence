<?php

namespace App\Services\Lifecycle;

use App\Enums\Role;
use App\Models\CbtExam;
use App\Models\Classroom;
use App\Models\GradeBook;
use App\Models\LegerDistribution;
use App\Models\Schedule;
use App\Models\ScheduleArchive;
use App\Models\School;
use App\Models\SemesterSwitch;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Notify\Notifier;
use App\Services\Platform\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pergantian semester Gasal → Genap.
 *  - Kalender semester (awal & akhir Gasal/Genap) diisi manual admin per tahun ajaran → settings.semester_calendar.
 *  - Cara pergantian: manual (admin menekan tombol, diingatkan H-7, hari-H, H+7) atau otomatis (lifecycle:daily pada/ setelah awal Genap).
 *  - Pergantian bisa dijadwalkan (pilihan disimpan di kalender, dijalankan lifecycle:daily) atau langsung.
 *  - Pilihan: lock = kunci | buka (nilai Daftar Nilai Gasal hanya-baca), schedules = tetap | arsip (jadwal KBM diarsipkan lalu dikosongkan), notify.
 *  - Bisa dibatalkan ≤ 7 hari (pengaturan & jadwal dipulihkan; data yang sempat tercatat di Genap tetap berlabel Genap).
 */
class SemesterChange
{
    public const DATES = ['gasal_start' => 'Awal Gasal', 'gasal_end' => 'Akhir Gasal', 'genap_start' => 'Awal Genap', 'genap_end' => 'Akhir Genap'];

    public const DEFAULT_OPTIONS = ['lock' => 'kunci', 'schedules' => 'tetap', 'notify' => true];

    public function __construct(private AuditLogger $audit, private Notifier $notifier) {}

    /** Usulan kalender bila belum diisi: Gasal = 6 bulan pertama tahun ajaran, Genap = sisanya. */
    public function suggestion(School $school): array
    {
        [$a, $b] = $school->academicYearRange($school->currentAcademicYear());
        $mid = CarbonImmutable::parse($a)->addMonths(6);

        return ['gasal_start' => $a, 'gasal_end' => $mid->subDay()->toDateString(), 'genap_start' => $mid->toDateString(), 'genap_end' => $b, 'mode' => 'manual', 'scheduled' => null];
    }

    /** @return array<string,string> pesan galat per tanggal (kosong = valid) */
    public function errors(School $school, array $c): array
    {
        [$ta, $tb] = $school->academicYearRange($school->currentAcademicYear());
        $e = [];
        if ($c['gasal_end'] <= $c['gasal_start']) {
            $e['gasal_end'] = 'Akhir semester Gasal harus setelah awal semester Gasal.';
        }
        if ($c['genap_end'] <= $c['genap_start']) {
            $e['genap_end'] = 'Akhir semester Genap harus setelah awal semester Genap.';
        }
        if ($c['genap_start'] <= $c['gasal_end']) {
            $e['genap_start'] = 'Awal Genap harus setelah akhir Gasal.';
        }
        foreach (self::DATES as $k => $label) {
            if ($c[$k] < $ta || $c[$k] > $tb) {
                $e[$k] ??= $label.' di luar tahun ajaran '.$school->currentAcademicYear().' ('.self::dmy($ta).'–'.self::dmy($tb).').';
            }
        }

        return $e;
    }

    /** Simpan kalender semester + cara pergantian. @return list<string> perubahan */
    public function saveCalendar(School $school, array $dates, string $mode, User $by): array
    {
        $old = $school->semesterCalendar();
        $isGenap = $school->currentSemester() === 'Genap';
        if ($old && $isGenap) { // Gasal sudah selesai: tanggalnya tidak bisa diubah lagi
            $dates['gasal_start'] = $old['gasal_start'];
            $dates['gasal_end'] = $old['gasal_end'];
        }
        if ($e = $this->errors($school, $dates)) {
            throw ValidationException::withMessages(collect($e)->mapWithKeys(fn ($m, $k) => ["cal.$k" => $m])->all());
        }
        $changes = [];
        foreach (self::DATES as $k => $label) {
            if (! $old || $old[$k] !== $dates[$k]) {
                $changes[] = $old ? "$label ".self::dmy($old[$k]).' → '.self::dmy($dates[$k]) : "$label ".self::dmy($dates[$k]);
            }
        }
        if (($old['mode'] ?? 'manual') !== $mode || ! $old) {
            $changes[] = 'pergantian '.($mode === 'auto' ? 'otomatis' : 'manual');
        }
        if (! $changes) {
            return [];
        }
        $scheduled = $old['scheduled'] ?? null;
        $current = $school->currentSemester();
        $settings = $school->settings ?? [];
        $settings['semester'] ??= $current; // periode tidak ikut berpindah diam-diam karena tanggal kalender
        $settings['semester_calendar'] = ['year' => $school->currentAcademicYear()] + $dates + ['mode' => $mode, 'scheduled' => $scheduled];
        $school->forceFill(['settings' => $settings])->save();
        $this->audit->log('term.calendar', 'Kalender semester '.$school->currentAcademicYear().($old ? ' diubah: ' : ' diisi: ').implode(', ', $changes), $school, $by);

        return $changes;
    }

    /** Pemeriksaan semester Gasal sebelum pergantian (peringatan saja, tidak memblokir). @return list<array{0:string,1:string,2:string}> [ok|wr|er, judul, catatan] */
    public function preflight(School $school): array
    {
        $term = $school->currentTerm();
        $cal = $school->semesterCalendar();
        $today = $school->localNow()->toDateString();
        $out = [];
        $classes = Classroom::query()->count();
        $dist = LegerDistribution::query()->where('term', $term)->count();
        $out[] = [$classes && $dist >= $classes ? 'ok' : 'wr', "Leger {$term}", "Didistribusikan ke {$dist} dari {$classes} kelas."];
        $books = GradeBook::query()->where('term', $term)->count();
        $out[] = [$books ? 'ok' : 'wr', 'Daftar Nilai '.$term, $books ? "{$books} daftar nilai tersimpan dan tetap bisa dibuka setelah pergantian." : 'Belum ada daftar nilai untuk periode ini.'];
        $cbt = CbtExam::query()->where('status', 'terbit')->where('ends_at', '>', now())->count();
        $out[] = [$cbt ? 'wr' : 'ok', $cbt ? "{$cbt} ujian CBT masih berjalan/terjadwal" : 'Tidak ada ujian CBT yang masih berjalan', $cbt ? 'Ujian tetap berjalan sampai selesai. Nilai CBT yang masuk setelah pergantian tercatat ke Genap.' : 'Aman untuk berganti periode.'];
        if ($cal && $today <= $cal['gasal_end']) {
            $out[] = ['er', 'Semester Gasal belum berakhir', 'Akhir Gasal di kalender '.self::dmy($cal['gasal_end']).'. Bila mulai hari ini, akhir Gasal diubah menjadi kemarin. Pilih "Sesuai kalender" untuk menjadwalkan.'];
        }

        return $out;
    }

    /** Jadwalkan pergantian pada awal Genap (dijalankan lifecycle:daily). */
    public function schedule(School $school, array $opt, User $by): void
    {
        $cal = $this->calendarOrFail($school);
        $settings = $school->settings ?? [];
        $settings['semester_calendar']['scheduled'] = $this->options($opt) + ['by' => $by->id, 'at' => now()->toIso8601String()];
        $school->forceFill(['settings' => $settings])->save();
        $this->audit->log('term.scheduled', 'Pergantian ke semester Genap '.$school->currentAcademicYear().' dijadwalkan '.self::dmy($cal['genap_start']).' · '.self::optionText($opt), $school, $by);
    }

    public function cancelSchedule(School $school, User $by): void
    {
        $settings = $school->settings ?? [];
        if (empty($settings['semester_calendar']['scheduled'])) {
            return;
        }
        $settings['semester_calendar']['scheduled'] = null;
        $school->forceFill(['settings' => $settings])->save();
        $this->audit->log('term.scheduled', 'Jadwal pergantian ke semester Genap dibatalkan', $school, $by);
    }

    /** Mulai semester Genap sekarang. */
    public function start(School $school, array $opt, ?User $by, bool $automatic = false): SemesterSwitch
    {
        $cal = $this->calendarOrFail($school);
        if ($school->currentSemester() !== 'Gasal') {
            throw ValidationException::withMessages(['semester' => 'Periode aktif sudah semester Genap.']);
        }
        $opt = $this->options($opt);
        $year = $school->currentAcademicYear();
        $fromTerm = $school->currentTerm();
        $today = $school->localNow()->startOfDay();

        $record = DB::transaction(function () use ($school, $cal, $opt, $year, $fromTerm, $today, $by, $automatic) {
            $settings = $school->settings ?? [];
            $snapshot = ['semester' => $settings['semester'] ?? null, 'leger_semester' => data_get($settings, 'leger.semester'),
                'semester_calendar' => $settings['semester_calendar'] ?? null, 'locked_terms' => $settings['locked_terms'] ?? null];

            $cal['scheduled'] = null;
            if ($today->toDateString() <= $cal['gasal_end']) {
                $cal['gasal_end'] = max($cal['gasal_start'], $today->subDay()->toDateString());
            }
            if ($today->toDateString() < $cal['genap_start']) {
                $cal['genap_start'] = $today->toDateString();
            }
            $settings['semester_calendar'] = ['year' => $year] + $cal;
            $settings['semester'] = 'Genap';
            unset($settings['leger']['semester']);
            if ($opt['lock'] === 'kunci') {
                $settings['locked_terms'] = array_values(array_unique(array_merge((array) ($settings['locked_terms'] ?? []), [$fromTerm])));
            }
            $school->forceFill(['settings' => $settings])->save();

            $record = SemesterSwitch::query()->create([
                'academic_year' => $year, 'from_semester' => 'Gasal', 'to_semester' => 'Genap', 'effective_date' => $cal['genap_start'],
                'automatic' => $automatic, 'options' => $opt, 'snapshot' => $snapshot, 'created_by' => $by?->id,
            ]);

            if ($opt['schedules'] === 'arsip') {
                $rows = Schedule::query()->with(['classroom:id,name', 'teacher:id,name'])->orderBy('classroom_id')->orderBy('day')->orderBy('period_start')->get();
                if ($rows->isNotEmpty()) {
                    ScheduleArchive::query()->create([
                        'academic_year' => $year, 'semester_switch_id' => $record->id, 'count' => $rows->count(),
                        'rows' => $rows->map(fn ($r) => $r->only(['id', 'classroom_id', 'teacher_id', 'subject', 'day', 'period_start', 'period_count'])
                            + ['classroom' => $r->classroom?->name, 'teacher' => $r->teacher?->name])->values()->all(),
                    ]);
                    Schedule::query()->whereIn('id', $rows->pluck('id'))->delete();
                }
            }

            return $record;
        });

        $this->audit->log('term.changed', "Semester Genap {$year} dimulai".($automatic ? ' otomatis' : '').' ('.self::dmy($record->effective_date->toDateString()).') · '.self::optionText($opt),
            $school, $by, ['semester_switch_id' => $record->id], $by ? null : 'Sistem');

        if ($opt['notify']) {
            $users = User::query()->whereIn('role', [Role::Teacher->value, Role::Student->value])->where('is_active', true)->get();
            $this->notifier->send($users, 'term_changed', "Semester Genap {$year} dimulai",
                'Mulai '.self::dmy($record->effective_date->toDateString()).' nilai, CBT, dan jurnal baru tercatat di semester Genap.', '#/dash');
        }
        if ($automatic) {
            $this->notifier->send(User::query()->where('role', Role::Admin->value)->where('is_active', true)->get(), 'term_changed',
                "Semester Genap {$year} sudah dimulai otomatis", 'Sesuai kalender semester. Bisa dibatalkan 7 hari di menu Tahun Ajaran & Kelulusan.', '/tahun-ajaran');
        }

        return $record;
    }

    /** Dipanggil lifecycle:daily: jalankan pergantian otomatis/terjadwal yang sudah jatuh tempo. */
    public function runDue(School $school): ?SemesterSwitch
    {
        $cal = $school->semesterCalendar();
        if (! $cal || $school->currentSemester() !== 'Gasal' || $school->localNow()->toDateString() < $cal['genap_start']) {
            return null;
        }
        if ($cal['mode'] !== 'auto' && ! $cal['scheduled']) {
            return null;
        }
        return $this->start($school, $cal['scheduled'] ?: self::DEFAULT_OPTIONS, null, true);
    }

    /** Batalkan pergantian (≤ 7 hari, hanya yang terakhir & periode masih Genap tahun yang sama). */
    public function undo(School $school, SemesterSwitch $sw, User $by): void
    {
        $last = SemesterSwitch::query()->whereNull('undone_at')->latest('id')->first();
        if (! $sw->canUndo() || $last?->id !== $sw->id || $school->currentAcademicYear() !== $sw->academic_year || $school->currentSemester() !== 'Genap') {
            throw ValidationException::withMessages(['undo' => 'Pergantian ini sudah tidak bisa dibatalkan (lewat '.SemesterSwitch::UNDO_DAYS.' hari, bukan yang terakhir, atau tahun ajaran sudah ditutup).']);
        }
        DB::transaction(function () use ($school, $sw) {
            $snap = $sw->snapshot ?? [];
            $settings = $school->settings ?? [];
            foreach (['semester', 'semester_calendar', 'locked_terms'] as $k) {
                if (($snap[$k] ?? null) === null) {
                    unset($settings[$k]);
                } else {
                    $settings[$k] = $snap[$k];
                }
            }
            if (($snap['leger_semester'] ?? null) !== null) {
                $settings['leger']['semester'] = $snap['leger_semester'];
            }
            if (! isset($settings['semester'])) {
                $settings['semester'] = 'Gasal';
            }
            if (is_array($settings['semester_calendar'] ?? null)) { // jangan langsung berganti lagi oleh tugas harian
                $settings['semester_calendar']['mode'] = 'manual';
                $settings['semester_calendar']['scheduled'] = null;
            }
            $school->forceFill(['settings' => $settings])->save();

            $archive = ScheduleArchive::query()->where('semester_switch_id', $sw->id)->first();
            if ($archive) {
                Schedule::query()->delete(); // jadwal Genap yang sempat diimpor diganti jadwal lama
                foreach ($archive->rows ?: [] as $r) {
                    if (! Classroom::query()->whereKey($r['classroom_id'])->exists()) {
                        continue;
                    }
                    $sch = new Schedule(['classroom_id' => $r['classroom_id'], 'subject' => $r['subject'], 'day' => $r['day'], 'period_start' => $r['period_start'], 'period_count' => $r['period_count']]);
                    $sch->teacher_id = Teacher::query()->whereKey($r['teacher_id'])->exists() ? $r['teacher_id'] : null;
                    $sch->save();
                }
                $archive->delete();
            }
            $sw->forceFill(['undone_at' => now()])->save();
        });
        $this->audit->log('term.changed', "Pergantian ke semester Genap {$sw->academic_year} dibatalkan · periode kembali Gasal", $school, $by, ['semester_switch_id' => $sw->id]);
    }

    /** Buka / kunci lagi nilai satu periode. */
    public function setLock(School $school, string $term, bool $locked, User $by): void
    {
        $settings = $school->settings ?? [];
        $list = array_values(array_diff((array) ($settings['locked_terms'] ?? []), [$term]));
        if ($locked) {
            $list[] = $term;
        }
        $settings['locked_terms'] = $list;
        $school->forceFill(['settings' => $settings])->save();
        $this->audit->log('term.lock', 'Nilai '.$term.($locked ? ' dikunci' : ' dibuka kembali untuk diubah guru'), $school, $by);
    }

    private function calendarOrFail(School $school): array
    {
        $cal = $school->semesterCalendar();
        if (! $cal) {
            throw ValidationException::withMessages(['semester' => 'Isi dan simpan kalender semester '.$school->currentAcademicYear().' dulu.']);
        }

        return $cal;
    }

    /** @return array{lock:string,schedules:string,notify:bool} */
    private function options(array $o): array
    {
        return [
            'lock' => in_array($o['lock'] ?? null, ['kunci', 'buka'], true) ? $o['lock'] : 'kunci',
            'schedules' => in_array($o['schedules'] ?? null, ['tetap', 'arsip'], true) ? $o['schedules'] : 'tetap',
            'notify' => filter_var($o['notify'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function optionText(array $o): string
    {
        return 'nilai Gasal '.(($o['lock'] ?? 'kunci') === 'kunci' ? 'dikunci' : 'tetap terbuka').', jadwal KBM '.(($o['schedules'] ?? 'tetap') === 'arsip' ? 'diarsipkan' : 'tetap');
    }

    public static function dmy(string $ymd): string
    {
        return CarbonImmutable::parse($ymd)->format('d/m/Y');
    }
}
