<?php

namespace App\Http\Controllers\Portal;

use App\Enums\AttendanceStatus;
use App\Http\Controllers\Controller;
use App\Models\AcademicYearClosure;
use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\SemesterSwitch;
use App\Services\Lifecycle\Exits;
use App\Services\Lifecycle\SemesterChange;
use App\Services\Lifecycle\YearClosure;
use App\Services\Platform\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Tahap 6: Tutup Tahun Ajaran, kelulusan, mutasi/keluar, dan Surat Keterangan Kehadiran. */
class LifecycleController extends Controller
{
    public function __construct(private TenantContext $tenant) {}

    public function index(Request $request, YearClosure $closure, SemesterChange $sem): View
    {
        $school = $this->tenant->get();
        $cal = $school->semesterCalendar();
        $tab = in_array($request->query('tab'), ['periode', 'tutup', 'riwayat'], true) ? $request->query('tab') : 'periode';

        return view('portal.lifecycle.year', [
            'tab' => $tab,
            'cal' => $cal,
            'calForm' => $cal ?? $sem->suggestion($school),
            'preflight' => $school->currentSemester() === 'Gasal' ? $sem->preflight($school) : [],
            'lastSwitch' => SemesterSwitch::query()->whereNull('undone_at')->where('academic_year', $school->currentAcademicYear())->latest('id')->first(),
            'switches' => SemesterSwitch::query()->with('creator:id,name')->latest('id')->limit(10)->get(),
            'termLog' => \App\Models\AuditLog::query()->where('school_id', $school->id)->where(fn ($q) => $q->where('action', 'like', 'term.%')->orWhere('action', 'year.closed'))
                ->latest('id')->limit(30)->get(['id', 'actor_name', 'action', 'description', 'created_at']),
            'lockedTerms' => (array) $school->setting('locked_terms', []),
            'schedules' => \App\Models\Schedule::query()->count(),
            'school' => $school,
            'p' => $closure->preview($school),
            'classrooms' => Classroom::query()->orderBy('name')->get(['id', 'name', 'grade']),
            'history' => AcademicYearClosure::query()->with('creator:id,name')->latest('id')->limit(10)->get(),
            'twoFactor' => (bool) request()->user()->two_factor_confirmed_at,
            'semester' => $school->currentSemester(),
            'yearStart' => $school->yearStart(),
            'range' => $school->academicYearRange($school->currentAcademicYear()),
            'canSetYear' => ! AcademicYearClosure::query()->whereNull('undone_at')->exists(),
            'years' => $this->years(),
        ]);
    }

    /** Periode: ganti semester (Gasal ↔ Genap), tanggal awal tahun ajaran, dan koreksi tahun ajaran (hanya sebelum pernah Tutup Tahun). */
    public function period(Request $request, \App\Services\Platform\AuditLogger $audit): RedirectResponse
    {
        $school = $this->tenant->get();
        $d = $request->validate([
            'semester' => ['nullable', 'in:Gasal,Genap'],
            'year_start_month' => ['nullable', 'integer', 'between:1,12'], 'year_start_day' => ['nullable', 'integer', 'between:1,28'],
            'academic_year' => ['nullable', 'regex:/^\d{4}\/\d{4}$/'],
        ], ['academic_year.regex' => 'Tahun ajaran ditulis seperti 2026/2027.'], ['academic_year' => 'tahun ajaran']);

        $settings = $school->settings ?? [];
        $before = $school->currentTerm();
        $msg = [];
        if (! empty($d['semester']) && $d['semester'] !== $school->currentSemester()) {
            $settings['semester'] = $d['semester'];
            unset($settings['leger']['semester']);
            $msg[] = "Semester {$d['semester']} dimulai";
        }
        if (! empty($d['year_start_month']) && ! empty($d['year_start_day'])) {
            $settings['year_start'] = sprintf('%02d-%02d', $d['year_start_month'], $d['year_start_day']);
            $msg[] = 'Awal tahun ajaran disimpan';
        }
        if (! empty($d['academic_year']) && $d['academic_year'] !== $school->currentAcademicYear()) {
            [$a, $b] = array_map('intval', explode('/', $d['academic_year']));
            if ($b !== $a + 1) {
                throw ValidationException::withMessages(['academic_year' => 'Tahun kedua harus satu tahun setelah tahun pertama (mis. 2026/2027).']);
            }
            if (AcademicYearClosure::query()->whereNull('undone_at')->exists()) {
                throw ValidationException::withMessages(['academic_year' => 'Tahun ajaran sudah dikelola lewat Tutup Tahun Ajaran. Ganti tahun dengan menutup tahun berjalan.']);
            }
            $settings['academic_year'] = $d['academic_year'];
            $msg[] = "Tahun ajaran dikoreksi menjadi {$d['academic_year']}";
        }
        if (! $msg) {
            return back()->with('ok', 'Tidak ada yang berubah.');
        }
        $school->forceFill(['settings' => $settings])->save();
        $audit->log('term.changed', "Periode diubah: {$before} → {$school->currentTerm()}", $school, $request->user());

        return back()->with('ok', implode('. ', $msg).'. Periode aktif sekarang '.$school->currentTerm().' (berlaku untuk Leger, Daftar Nilai, dan CBT).');
    }

    /** Kalender semester: awal & akhir Gasal/Genap (tanggal/bulan/tahun) + cara pergantian. */
    public function calendar(Request $request, SemesterChange $sem): RedirectResponse
    {
        $school = $this->tenant->get();
        $rules = ['mode' => ['required', 'in:manual,auto']];
        foreach (array_keys(SemesterChange::DATES) as $k) {
            $rules["cal.$k.d"] = ['required', 'integer', 'between:1,31'];
            $rules["cal.$k.m"] = ['required', 'integer', 'between:1,12'];
            $rules["cal.$k.y"] = ['required', 'integer', 'between:2000,2100'];
        }
        $d = $request->validate($rules, [], ['mode' => 'cara pergantian']);
        $dates = [];
        foreach (SemesterChange::DATES as $k => $label) {
            [$dd, $mm, $yy] = [(int) $d['cal'][$k]['d'], (int) $d['cal'][$k]['m'], (int) $d['cal'][$k]['y']];
            if (! checkdate($mm, $dd, $yy)) {
                throw ValidationException::withMessages(["cal.$k" => "$label: tanggal $dd/$mm/$yy tidak ada di kalender."]);
            }
            $dates[$k] = sprintf('%04d-%02d-%02d', $yy, $mm, $dd);
        }
        $changes = $sem->saveCalendar($school, $dates, $d['mode'], $request->user());

        return redirect()->route('portal.year')->with('ok', $changes ? 'Kalender semester '.$school->currentAcademicYear().' disimpan: '.implode('; ', $changes).'.' : 'Tidak ada yang berubah.');
    }

    /** Mulai semester Genap: sekarang, atau dijadwalkan sesuai awal Genap di kalender. */
    public function startGenap(Request $request, SemesterChange $sem): RedirectResponse
    {
        $school = $this->tenant->get();
        $d = $request->validate([
            'when' => ['required', 'in:now,jadwal'], 'lock' => ['required', 'in:kunci,buka'], 'schedules' => ['required', 'in:tetap,arsip'],
            'notify' => ['nullable', 'boolean'], 'confirm' => ['required', 'string', 'max:20'],
        ], [], ['confirm' => 'konfirmasi']);
        $this->confirm($request, $d['confirm'], 'GENAP');
        $cal = $school->semesterCalendar();
        $opt = ['lock' => $d['lock'], 'schedules' => $d['schedules'], 'notify' => $request->boolean('notify')];
        if ($d['when'] === 'jadwal' && $cal && $school->localNow()->toDateString() < $cal['genap_start']) {
            $sem->schedule($school, $opt, $request->user());

            return redirect()->route('portal.year')->with('ok', 'Pergantian dijadwalkan. Periode tetap Gasal sampai '.\Carbon\Carbon::parse($cal['genap_start'])->translatedFormat('j F Y')
                .', lalu pindah otomatis ke Genap pada pagi hari itu. Jadwal bisa dibatalkan kapan saja.');
        }
        $sw = $sem->start($school, $opt, $request->user());

        return redirect()->route('portal.year')->with('ok', "Semester Genap {$sw->academic_year} dimulai. Periode aktif sekarang ".$school->fresh()->currentTerm()
            .' (berlaku untuk Leger, Daftar Nilai, CBT, dan jurnal).'.($opt['notify'] ? ' Pemberitahuan dikirim ke guru & siswa.' : '')
            .' Bisa dibatalkan sampai '.$sw->undoUntil()->timezone($school->timezone)->translatedFormat('j F Y').'.');
    }

    public function cancelSchedule(Request $request, SemesterChange $sem): RedirectResponse
    {
        $sem->cancelSchedule($this->tenant->get(), $request->user());

        return redirect()->route('portal.year')->with('ok', 'Jadwal pergantian dibatalkan. Periode tetap Gasal sampai kamu menekan "Mulai semester Genap".');
    }

    public function undoSemester(Request $request, SemesterChange $sem, SemesterSwitch $semesterSwitch): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'string', 'max:20']], [], ['confirm' => 'konfirmasi']);
        $this->confirm($request, $request->input('confirm'), 'GENAP');
        $sem->undo($this->tenant->get(), $semesterSwitch, $request->user());

        return redirect()->route('portal.year', ['tab' => 'riwayat'])->with('ok', 'Pergantian dibatalkan. Periode aktif kembali '.$this->tenant->get()->fresh()->currentTerm()
            .'. Data yang sempat tercatat di Genap tetap tersimpan dengan label Genap.');
    }

    /** Kunci / buka kunci nilai satu periode (Daftar Nilai). */
    public function lockTerm(Request $request, SemesterChange $sem): RedirectResponse
    {
        $d = $request->validate(['term' => ['required', 'regex:/^(Gasal|Genap) \d{4}\/\d{4}$/'], 'locked' => ['required', 'boolean']]);
        $sem->setLock($this->tenant->get(), $d['term'], $request->boolean('locked'), $request->user());

        return back()->with('ok', 'Nilai '.$d['term'].($request->boolean('locked') ? ' dikunci (hanya lihat).' : ' dibuka kembali: guru bisa memperbaiki nilai.'));
    }

    /** @return list<string> tahun ajaran yang punya data, terbaru dulu */
    private function years(): array
    {
        $school = $this->tenant->get();

        return \App\Models\StudentEnrollment::query()->distinct()->pluck('academic_year')
            ->merge(AcademicYearClosure::query()->whereNull('undone_at')->pluck('from_year'))
            ->push($school->currentAcademicYear())
            ->filter(fn ($y) => preg_match('/^\d{4}\/\d{4}$/', (string) $y))->unique()->sortDesc()->values()->all();
    }

    /** Arsip satu tahun ajaran: siswa per kelas, rekap kehadiran, buku nilai, kas kelas, dan jadwal yang diarsipkan. */
    public function archive(string $year, YearClosure $closure): View
    {
        $year = str_replace('-', '/', $year);
        abort_unless(preg_match('/^\d{4}\/\d{4}$/', $year), 404);
        $school = $this->tenant->get();
        [$start, $end] = $school->academicYearRange($year);

        $enr = \App\Models\StudentEnrollment::query()->where('academic_year', $year)->get(['student_id', 'classroom_name', 'status']);
        $classOf = $enr->pluck('classroom_name', 'student_id');
        $att = Attendance::query()->whereBetween('date', [$start, $end])->whereIn('student_id', $classOf->keys())
            ->selectRaw('student_id, status, count(*) as n')->groupBy('student_id', 'status')->get();
        $classes = [];
        foreach ($enr as $e) {
            $k = $e->classroom_name ?? '(tanpa kelas)';
            $classes[$k] ??= ['name' => $k, 'students' => 0, 'status' => [], 'H' => 0, 'S' => 0, 'I' => 0, 'A' => 0];
            $classes[$k]['students']++;
            $classes[$k]['status'][$e->status] = ($classes[$k]['status'][$e->status] ?? 0) + 1;
        }
        foreach ($att as $r) {
            $k = $classOf[$r->student_id] ?? '(tanpa kelas)';
            if (isset($classes[$k]) && in_array($r->status, ['H', 'S', 'I', 'A'], true)) {
                $classes[$k][$r->status] += (int) $r->n;
            }
        }
        ksort($classes, SORT_NATURAL);

        $books = \App\Models\GradeBook::query()->whereIn('term', ['Gasal '.$year, 'Genap '.$year])
            ->with(['classroom:id,name', 'teacher:id,name'])->withCount('entries')->orderBy('term')->orderBy('subject')->get()
            ->groupBy('term');

        $cash = collect($closure->balances($year))->sortBy('name', SORT_NATURAL)->values();
        $sched = \App\Models\ScheduleArchive::query()->where('academic_year', $year)->latest('id')->first(['id', 'count', 'created_at']);

        return view('portal.lifecycle.archive', [
            'school' => $school, 'year' => $year, 'years' => $this->years(), 'range' => [$start, $end],
            'classes' => array_values($classes), 'books' => $books, 'cash' => $cash, 'sched' => $sched,
            'closure' => AcademicYearClosure::query()->where('from_year', $year)->whereNull('undone_at')->latest('id')->first(),
            'current' => $year === $school->currentAcademicYear(),
        ]);
    }

    /** Jadwal KBM yang diarsipkan saat Tutup Tahun Ajaran (CSV). */
    public function archivedSchedule(string $year)
    {
        $year = str_replace('-', '/', $year);
        $row = \App\Models\ScheduleArchive::query()->where('academic_year', $year)->latest('id')->first();
        abort_unless($row, 404);
        $days = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
        $rows = collect($row->rows ?: [])->map(fn ($r) => [$r['classroom'] ?? '', $days[$r['day']] ?? $r['day'], $r['period_start'],
            $r['period_start'] + max(1, (int) $r['period_count']) - 1, $r['subject'], $r['teacher'] ?? '']);

        return \App\Support\Csv::download('jadwal-'.str_replace('/', '-', $year).'.csv', ['Kelas', 'Hari', 'Jam ke (mulai)', 'Jam ke (selesai)', 'Mapel', 'Guru'], $rows);
    }

    public function close(Request $request, YearClosure $closure): RedirectResponse
    {
        $data = $request->validate([
            'mapping' => ['required', 'array'], 'mapping.*' => ['required', 'string', 'max:20'],
            'repeaters' => ['nullable', 'array'], 'repeaters.*' => ['integer'],
            'confirm' => ['required', 'string', 'max:20'],
            'options' => ['nullable', 'array'],
            'options.roles' => ['nullable', 'in:reset,keep'], 'options.homeroom' => ['nullable', 'in:tetap,ikut'],
            'options.schedules' => ['nullable', 'in:tetap,arsip'], 'options.cash' => ['nullable', 'in:bawa,arsip'],
        ], [], ['confirm' => 'konfirmasi']);
        $this->confirm($request, $data['confirm']);

        $r = $closure->execute($this->tenant->get(), $data['mapping'], $data['repeaters'] ?? [], $request->user(), $data['options'] ?? []);
        $s = $r->summary;

        return redirect()->route('portal.year')->with('ok', "Tahun ajaran {$r->to_year} dimulai (semester Gasal): {$s['naik']} naik kelas, {$s['tinggal']} tinggal kelas, {$s['lulus']} lulus. Bisa dibatalkan sampai ".AcademicYearClosure::UNDO_DAYS.' hari ke depan.');
    }

    public function undo(Request $request, YearClosure $closure, AcademicYearClosure $academicYearClosure): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'string', 'max:20']], [], ['confirm' => 'konfirmasi']);
        $this->confirm($request, $request->input('confirm'));
        $closure->undo($this->tenant->get(), $academicYearClosure, $request->user());

        return redirect()->route('portal.year')->with('ok', "Penutupan {$academicYearClosure->from_year} dibatalkan. Kelas siswa, pengurus kelas, wali kelas, kas, jadwal, dan periode kembali seperti sebelumnya.");
    }

    /** Langkah berisiko: kode 2FA bila aktif, kalau tidak ketik TUTUP. */
    private function confirm(Request $request, string $input, string $word = 'TUTUP'): void
    {
        $u = $request->user();
        if ($u->two_factor_confirmed_at) {
            $step = app(Totp::class)->verify((string) $u->two_factor_secret, preg_replace('/\s+/', '', $input), $u->two_factor_last_step);
            if ($step === null) {
                throw ValidationException::withMessages(['confirm' => 'Kode 2FA salah. Masukkan kode terbaru dari aplikasi authenticator.']);
            }
            $u->forceFill(['two_factor_last_step' => $step])->save();

            return;
        }
        if (strtoupper(trim($input)) !== $word) {
            throw ValidationException::withMessages(['confirm' => "Ketik {$word} untuk mengonfirmasi."]);
        }
    }

    public function studentExit(Request $request, Exits $exits, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(Exits::STUDENT_TYPES))],
            'date' => ['required', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $exits->student($this->tenant->get(), $student, $data['type'], $data['date'], $data['reason'] ?? null, $request->user());

        return back()->with('ok', "{$student->name} dicatat: ".Exits::STUDENT_TYPES[$data['type']].'. Akun dinonaktifkan; riwayat kehadiran tetap tersimpan.');
    }

    public function studentReactivate(Request $request, Exits $exits, Student $student): RedirectResponse
    {
        $data = $request->validate(['classroom_id' => ['nullable', 'integer']]);
        $exits->reactivateStudent($this->tenant->get(), $student, $request->user(), $data['classroom_id'] ?? null);

        return back()->with('ok', "{$student->name} aktif kembali.");
    }

    public function teacherExit(Request $request, Exits $exits, Teacher $teacher): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(Exits::TEACHER_TYPES))],
            'date' => ['required', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $exits->teacher($this->tenant->get(), $teacher, $data['type'], $data['date'], $data['reason'] ?? null, $request->user());

        return back()->with('ok', "{$teacher->name} dicatat: ".Exits::TEACHER_TYPES[$data['type']].'. Akun dinonaktifkan; jurnal & absensinya tetap tersimpan.');
    }

    public function teacherReactivate(Request $request, Exits $exits, Teacher $teacher): RedirectResponse
    {
        $exits->reactivateTeacher($this->tenant->get(), $teacher, $request->user());

        return back()->with('ok', "{$teacher->name} aktif kembali.");
    }

    /** Mutasi masuk: siswa pindahan langsung ke kelas tujuan, password awal acak ditampilkan sekali. */
    public function transferIn(Request $request, \App\Services\Platform\AuditLogger $audit): RedirectResponse
    {
        $school = $this->tenant->get();
        $request->merge(['nis' => preg_replace('/\s+/', '', (string) $request->input('nis'))]);
        $d = $request->validate([
            'nis' => ['required', 'string', 'max:32', \Illuminate\Validation\Rule::unique('students')->where('school_id', $school->id),
                \Illuminate\Validation\Rule::unique('users', 'username')->where('school_id', $school->id)],
            'nisn' => ['nullable', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'in:L,P'],
            'classroom_id' => ['required', 'integer'],
            'origin' => ['nullable', 'string', 'max:120'],
        ], [], ['nis' => 'NIS', 'name' => 'nama', 'classroom_id' => 'kelas', 'origin' => 'asal sekolah']);
        $class = Classroom::query()->find($d['classroom_id']);
        if (! $class) {
            throw ValidationException::withMessages(['classroom_id' => 'Kelas tidak ditemukan.']);
        }
        $quota = $school->effectiveStudentQuota();
        if ($quota !== null && Student::query()->where('is_active', true)->count() >= $quota) {
            throw ValidationException::withMessages(['nis' => "Kuota paket penuh ({$quota} siswa). Tingkatkan paket untuk menambah siswa."]);
        }

        $pw = strtolower(\Illuminate\Support\Str::password(8, symbols: false));
        $student = \Illuminate\Support\Facades\DB::transaction(function () use ($d, $pw, $school) {
            $u = \App\Models\User::create(['role' => \App\Enums\Role::Student, 'username' => $d['nis'], 'name' => $d['name'], 'password' => $pw, 'must_change_password' => true]);
            $s = Student::create(['user_id' => $u->id, 'nis' => $d['nis'], 'nisn' => $d['nisn'] ?? null, 'name' => $d['name'], 'gender' => $d['gender'] ?? null, 'classroom_id' => $d['classroom_id']]);
            \App\Models\StudentEnrollment::query()->where('student_id', $s->id)->where('academic_year', $school->currentAcademicYear())->update(['status' => 'mutasi_masuk']);

            return $s;
        });
        $audit->log('student.transfer_in', "Siswa pindahan {$student->nis} masuk kelas {$class->name}".(! empty($d['origin']) ? " dari {$d['origin']}" : ''), $school, $request->user(), ['student_id' => $student->id]);

        return back()->with('ok', "{$student->name} terdaftar di kelas {$class->name}. Bagikan password awal di bawah; siswa wajib menggantinya saat login pertama.")
            ->with('temp_password', ['name' => $student->name, 'username' => $student->nis, 'password' => $pw]);
    }

    /** Arsip tahun ajaran yang ditutup: daftar siswa, status kenaikan, kelas baru, dan rekap kehadiran (CSV). */
    public function exportClosure(AcademicYearClosure $academicYearClosure)
    {
        $c = $academicYearClosure;
        [$start, $end] = $this->tenant->get()->academicYearRange($c->from_year);
        $from = \App\Models\StudentEnrollment::query()->with('student:id,nis,nisn,name')->where('academic_year', $c->from_year)->orderBy('classroom_name')->get();
        $to = \App\Models\StudentEnrollment::query()->where('academic_year', $c->to_year)->pluck('classroom_name', 'student_id');
        $att = Attendance::query()->whereBetween('date', [$start, $end])
            ->selectRaw('student_id, status, count(*) as n')->groupBy('student_id', 'status')->get()
            ->groupBy('student_id')->map(fn ($g) => $g->pluck('n', 'status'));
        $label = ['naik' => 'Naik kelas', 'tinggal' => 'Tinggal kelas', 'lulus' => 'Lulus', 'aktif' => 'Tetap', 'mutasi_masuk' => 'Mutasi masuk', 'mutasi_keluar' => 'Mutasi keluar', 'keluar' => 'Keluar', 'nonaktif' => 'Nonaktif'];
        $rows = $from->map(function ($e) use ($to, $att, $label) {
            $s = $att[$e->student_id] ?? collect();
            $v = fn (AttendanceStatus $st) => (int) ($s[$st->value] ?? 0);

            return [$e->student?->nis, $e->student?->nisn, $e->student?->name, $e->classroom_name, $label[$e->status] ?? $e->status, $to[$e->student_id] ?? '',
                $v(AttendanceStatus::Present), $v(AttendanceStatus::Sick), $v(AttendanceStatus::Permit), $v(AttendanceStatus::Absent)];
        });

        return \App\Support\Csv::download('arsip-'.str_replace('/', '-', $c->from_year).'.csv',
            ['NIS', 'NISN', 'Nama', 'Kelas '.$c->from_year, 'Status', 'Kelas '.$c->to_year, 'Hadir', 'Sakit', 'Izin', 'Alpa'], $rows);
    }

    /** Surat Keterangan Kehadiran (untuk mutasi/lulus): rekap H/S/I/A per tahun ajaran. */
    public function certificate(Student $student): View
    {
        $school = $this->tenant->get();
        $rows = $student->enrollments()->orderBy('academic_year')->get();
        $recap = [];
        foreach ($rows as $e) {
            $counts = Attendance::query()->where('student_id', $student->id)
                ->whereBetween('date', $school->academicYearRange($e->academic_year))
                ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
            $n = fn (AttendanceStatus $s) => (int) ($counts[$s->value] ?? 0);
            $total = $counts->sum();
            $recap[] = [
                'year' => $e->academic_year, 'class' => $e->classroom_name ?? '-', 'status' => $e->status,
                'H' => $n(AttendanceStatus::Present), 'S' => $n(AttendanceStatus::Sick), 'I' => $n(AttendanceStatus::Permit), 'A' => $n(AttendanceStatus::Absent),
                'pct' => $total ? round($n(AttendanceStatus::Present) / $total * 100, 1) : null,
            ];
        }

        return view('portal.lifecycle.certificate', [
            'school' => $school, 's' => $student, 'recap' => $recap,
            'principal' => $school->setting('leger.principal_name'), 'nip' => $school->setting('leger.principal_nip'),
            'city' => $school->setting('leger.city'),
            'number' => sprintf('%03d/SKK/%s/%s', $student->id, now()->format('m'), now()->format('Y')),
        ]);
    }
}
