<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\Extracurricular;
use App\Models\ExtracurricularAttendance;
use App\Models\ExtracurricularEvaluation;
use App\Models\ExtracurricularMember;
use App\Models\ExtracurricularSession;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\DeviceBinding;
use App\Services\ExtracurricularService;
use App\Services\StoredUpload;
use App\Tenancy\TenantFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Menu Ekskul (admin, guru, siswa). Alur & hak akses: lihat ExtracurricularService.
 * Kolom template "Ekstrakurikuler MyPresence.xlsx" dipetakan ke tabel extracurricular_*; tahun ajaran & semester
 * selalu dari periode sekolah (menu Tahun Ajaran), tidak diketik ulang.
 */
class ExtracurricularController extends Controller
{
    public function __construct(private ExtracurricularService $svc, private TenantFiles $files) {}

    // ── Daftar & master ──────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        $year = $this->svc->year();
        $q = Extracurricular::query()->with('teacher:id,name')->orderBy('name');
        if ($u->role === Role::Teacher) {
            $q->where('teacher_id', $u->teacher?->id ?? 0);
        } elseif ($u->role === Role::Student) {
            $q->whereIn('id', ExtracurricularMember::query()->active()->where('student_id', $u->student?->id ?? 0)->where('academic_year', $year)->select('extracurricular_id'));
        }
        $list = $q->get();
        $ids = $list->pluck('id');
        $members = ExtracurricularMember::query()->active()->whereIn('extracurricular_id', $ids)->where('academic_year', $year)
            ->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');
        $pending = ExtracurricularMember::query()->where('status', ExtracurricularMember::PENDING)->whereIn('extracurricular_id', $ids)->where('academic_year', $year)
            ->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');
        $sessions = ExtracurricularSession::query()->whereIn('extracurricular_id', $ids)->where('academic_year', $year)
            ->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');
        $sessIds = ExtracurricularSession::query()->whereIn('extracurricular_id', $ids)->where('academic_year', $year)->pluck('extracurricular_id', 'id');
        $att = ExtracurricularAttendance::query()->whereIn('extracurricular_session_id', $sessIds->keys())
            ->selectRaw("extracurricular_session_id sid, sum(case when status='H' then 1 else 0 end) h, count(*) n")->groupBy('extracurricular_session_id')->get();
        $pct = [];
        foreach ($att as $r) {
            $eid = $sessIds[$r->sid];
            $pct[$eid] = [($pct[$eid][0] ?? 0) + (int) $r->h, ($pct[$eid][1] ?? 0) + (int) $r->n];
        }

        return response()->json([
            'year' => $year, 'semester' => $this->svc->semester(),
            'items' => $list->map(fn (Extracurricular $e) => $this->present($e) + [
                'members' => (int) ($members[$e->id] ?? 0), 'pending' => (int) ($pending[$e->id] ?? 0), 'sessions' => (int) ($sessions[$e->id] ?? 0),
                'attendance_percent' => ! empty($pct[$e->id][1]) ? round($pct[$e->id][0] / $pct[$e->id][1] * 100, 1) : null,
            ])->values(),
            'meta' => [
                'categories' => Extracurricular::CATEGORIES, 'days' => Extracurricular::DAYS, 'roles' => ExtracurricularMember::ROLES, 'grades' => ExtracurricularMember::GRADES,
                'teachers' => $u->role === Role::Admin ? Teacher::query()->where('status', 'aktif')->orderBy('name')->get(['id', 'name', 'nik']) : [],
                'can_create' => $u->role === Role::Admin,
                'leger_names' => $u->role === Role::Admin ? app(\App\Services\LegerService::class)->extraNames($this->svc->school()) : [],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validateMaster($request);
        $d['code'] = $d['code'] ?? Extracurricular::nextCode();
        $d['teacher_assigned_at'] = ! empty($d['teacher_id']) ? $this->svc->now()->toDateString() : null;
        $e = Extracurricular::create($d);
        $this->notifyCoach($e);

        return response()->json(['message' => 'Ekskul '.$e->name.' dibuat.', 'item' => $this->present($e->load('teacher:id,name'))], 201);
    }

    public function update(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $d = $this->validateMaster($request, $ekskul);
        if (array_key_exists('teacher_id', $d) && (int) $d['teacher_id'] !== (int) $ekskul->teacher_id) {
            $d['teacher_assigned_at'] = $d['teacher_id'] ? $this->svc->now()->toDateString() : null;
        }
        $newCoach = isset($d['teacher_assigned_at']) && $d['teacher_id'];
        $ekskul->update($d);
        if ($newCoach) {
            $this->notifyCoach($ekskul);
        }

        return response()->json(['message' => 'Ekskul disimpan.', 'item' => $this->present($ekskul->load('teacher:id,name'))]);
    }

    public function destroy(Extracurricular $ekskul): JsonResponse
    {
        if ($ekskul->sessions()->exists()) {
            abort(422, 'Ekskul ini sudah punya riwayat pertemuan. Nonaktifkan saja supaya rekap tetap tersimpan.');
        }
        $ekskul->delete();

        return response()->json(['message' => 'Ekskul dihapus.']);
    }

    /** Impor sheet "Master Ekskul" dari template Excel sekolah (Kode, Nama, Kategori, Tahun Ajaran, Hari, Jam Mulai, Jam Selesai, Lokasi, Kuota, Guru Koordinator, Status, Catatan). */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $f = $request->file('file');
        if (strtolower($f->getClientOriginalExtension()) !== 'xlsx') {
            throw ValidationException::withMessages(['file' => 'Unggah berkas .xlsx (template Ekstrakurikuler MyPresence).']);
        }
        $sheets = collect(app(\App\Services\Import\SpreadsheetReader::class)->read($f->getRealPath(), 'xlsx'))->mapWithKeys(fn ($r, $n) => [mb_strtolower(trim($n)) => $r]);
        $rows = $sheets['master ekskul'] ?? null;
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'Sheet "Master Ekskul" tidak ditemukan.']);
        }
        $head = null;
        $teachers = Teacher::query()->get(['id', 'name', 'nik']);
        $days = array_change_key_case(array_flip(Extracurricular::DAYS));
        $made = $updated = 0;
        $skipped = [];
        foreach ($rows as $i => $row) {
            $row = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row);
            if ($head === null) {
                if (mb_strtolower((string) ($row[0] ?? '')) === 'kode ekskul') {
                    $head = $i;
                }

                continue;
            }
            $name = (string) ($row[1] ?? '');
            if ($name === '') {
                continue;
            }
            $tname = mb_strtolower((string) ($row[9] ?? ''));
            $teacher = $tname === '' ? null : $teachers->first(fn ($t) => mb_strtolower($t->name) === $tname || $t->nik === $tname || str_starts_with(mb_strtolower($t->name), $tname));
            if ($tname !== '' && ! $teacher) {
                $skipped[] = 'baris '.($i + 1).': guru "'.$row[9].'" tidak ditemukan (ekskul tetap dibuat tanpa koordinator)';
            }
            $data = [
                'name' => mb_substr($name, 0, 80), 'category' => mb_substr((string) ($row[2] ?? ''), 0, 40) ?: null,
                'day' => $days[mb_strtolower((string) ($row[4] ?? ''))] ?? null,
                'starts_at' => $this->hm($row[5] ?? null), 'ends_at' => $this->hm($row[6] ?? null),
                'location' => mb_substr((string) ($row[7] ?? ''), 0, 120) ?: null, 'quota' => is_numeric($row[8] ?? null) ? (int) $row[8] : null,
                'status' => mb_strtolower((string) ($row[10] ?? 'aktif')) === 'nonaktif' ? 'nonaktif' : 'aktif',
                'notes' => mb_substr((string) ($row[11] ?? ''), 0, 500) ?: null,
            ] + ($teacher ? ['teacher_id' => $teacher->id] : []);
            $code = mb_strtoupper(mb_substr((string) ($row[0] ?? ''), 0, 20));
            $e = $code !== '' ? Extracurricular::query()->where('code', $code)->first() : Extracurricular::query()->where('name', $data['name'])->first();
            if ($e) {
                $newCoach = $teacher && $teacher->id !== $e->teacher_id;
                if ($newCoach) {
                    $data['teacher_assigned_at'] = $this->svc->now()->toDateString();
                }
                $e->update($data);
                if ($newCoach) {
                    $this->notifyCoach($e);
                }
                $updated++;
            } else {
                $this->notifyCoach(Extracurricular::create($data + ['code' => $code ?: Extracurricular::nextCode(), 'teacher_assigned_at' => $teacher ? $this->svc->now()->toDateString() : null]));
                $made++;
            }
        }

        return response()->json(['message' => "$made ekskul baru, $updated diperbarui.".($skipped ? ' Catatan: '.implode('; ', array_slice($skipped, 0, 5)).'.' : '')]);
    }

    // ── Detail satu ekskul ───────────────────────────────────────────

    public function show(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $acc = $this->allow($request, $ekskul);
        $year = $this->svc->year();
        $sem = $this->svc->semester();
        $manage = $this->svc->canManage($acc);
        $members = ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->get()->keyBy('student_id');
        $recap = collect($this->svc->recap($ekskul, $year))->map(function ($r) use ($members, $sem) {
            $m = $members[$r['student']['id']];

            return $r + ['member_id' => $m->id, 'can_record' => $m->can_record, 'grade' => $m->grades[$sem] ?? null, 'sent' => $m->sentGrade($sem), 'role_assigned_at' => $m->role_assigned_at?->toDateString()];
        });
        $leger = $manage ? $this->legerInfo($ekskul, $members, $sem) : null;
        if ($leger) {
            $recap = $recap->map(fn ($r) => $r + ['leger_column' => $leger['by_student'][$r['student']['id']] ?? null]);
            unset($leger['by_student']);
        }
        if (! $manage) {
            // Anggota biasa hanya melihat rekap dirinya; daftar anggota tetap terlihat (nama, kelas, jabatan).
            $me = $request->user()->student?->id;
            $recap = $recap->map(fn ($r) => $r['student']['id'] === $me ? $r : ['student' => $r['student'], 'role' => $r['role']]);
        }
        $sessions = ExtracurricularSession::query()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->withCount([
            'attendances as hadir' => fn ($q) => $q->where('status', 'H'), 'attendances as tercatat',
        ])->orderByDesc('date')->get();
        $eval = ExtracurricularEvaluation::query()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->where('semester', $sem)->first();

        return response()->json([
            'item' => $this->present($ekskul->load('teacher:id,name')),
            'access' => $acc, 'can_manage' => $manage, 'can_record' => $this->svc->canRecord($acc),
            'year' => $year, 'semester' => $sem, 'today' => $this->svc->now()->toDateString(),
            'qr' => $manage ? ['payload' => $this->svc->qrPayload($ekskul)] : null,
            'members' => $recap->values(), 'leger' => $leger,
            'sessions' => $sessions->map(fn ($s) => $this->presentSession($s) + ['hadir' => $s->hadir, 'tercatat' => $s->tercatat])->values(),
            'evaluation' => $eval?->only(array_merge(ExtracurricularEvaluation::FIELDS, ['updated_at'])),
            'pending' => $manage ? ExtracurricularMember::query()->with('student.classroom:id,name')->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)
                ->where('status', ExtracurricularMember::PENDING)->orderBy('requested_at')->get()->map(fn ($m) => [
                    'member_id' => $m->id, 'requested_at' => $m->requested_at?->toIso8601String(),
                    'student' => ['id' => $m->student_id, 'nis' => $m->student?->nis, 'name' => $m->student?->name, 'classroom' => $m->student?->classroom?->name],
                    'other' => ExtracurricularMember::query()->active()->where('student_id', $m->student_id)->where('academic_year', $m->academic_year)->count(),
                ])->values() : [],
            'last_year_members' => $manage ? ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', '<', $year)->count() : 0,
            'classrooms' => $manage ? Classroom::query()->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    /** Calon anggota (siswa aktif) untuk dipilih guru: cari nama/NIS atau per kelas. */
    public function candidates(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $q = trim((string) $request->query('q'));
        $in = ExtracurricularMember::query()->whereIn('status', [ExtracurricularMember::ACTIVE, ExtracurricularMember::PENDING])->where('extracurricular_id', $ekskul->id)->where('academic_year', $this->svc->year())->pluck('student_id');

        return response()->json(Student::query()->with('classroom:id,name')->where('is_active', true)->whereNotIn('id', $in)
            ->when($request->integer('classroom_id'), fn ($b, $id) => $b->where('classroom_id', $id))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('nis', 'like', "%$q%")))
            ->when(! $request->integer('classroom_id') && $q === '', fn ($b) => $b->whereRaw('1 = 0'))
            ->orderBy('name')->limit(80)->get(['id', 'nis', 'name', 'classroom_id'])
            ->map(fn ($s) => ['id' => $s->id, 'nis' => $s->nis, 'name' => $s->name, 'classroom' => $s->classroom?->name]));
    }

    public function addMembers(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $d = $request->validate(['student_ids' => ['nullable', 'array', 'max:300'], 'student_ids.*' => ['integer'], 'nis' => ['nullable', 'string', 'max:5000']]);
        $ids = collect($d['student_ids'] ?? []);
        $notFound = [];
        if (! empty($d['nis'])) {
            $list = collect(preg_split('/[\s,;]+/', $d['nis']))->filter()->unique();
            $found = Student::query()->where('is_active', true)->whereIn('nis', $list)->pluck('id', 'nis');
            $notFound = $list->diff($found->keys())->values()->all();
            $ids = $ids->merge($found->values());
        }
        $year = $this->svc->year();
        $students = Student::query()->where('is_active', true)->whereIn('id', $ids->unique())->pluck('id');
        $have = ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->pluck('student_id');
        $new = $students->diff($have);
        // Batas 3 ekskul per siswa juga berlaku saat guru menambah langsung.
        $full = $this->fullStudents($new, $year);
        $new = $new->diff($full);
        if ($ekskul->quota && $have->count() + $new->count() > $ekskul->quota) {
            throw ValidationException::withMessages(['student_ids' => 'Kuota '.$ekskul->name.' '.$ekskul->quota.' siswa. Sisa '.max(0, $ekskul->quota - $have->count()).' kursi.']);
        }
        foreach ($new as $sid) {
            $m = ExtracurricularMember::query()->firstOrNew(['extracurricular_id' => $ekskul->id, 'student_id' => $sid, 'academic_year' => $year]);
            $m->fill(['status' => ExtracurricularMember::ACTIVE, 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => null])->save();
        }
        if ($full->isNotEmpty()) {
            $names = Student::query()->whereIn('id', $full)->pluck('name')->implode(', ');

            return response()->json(['message' => $new->count().' anggota ditambahkan. Sudah ikut '.ExtracurricularMember::MAX_PER_STUDENT.' ekskul, tidak ditambahkan: '.$names.'.'
                .($notFound ? ' NIS tidak ditemukan: '.implode(', ', array_slice($notFound, 0, 10)).'.' : '')]);
        }

        return response()->json(['message' => $new->count().' anggota ditambahkan.'.($notFound ? ' NIS tidak ditemukan: '.implode(', ', array_slice($notFound, 0, 10)).'.' : '')]);
    }

    /** Salin anggota tahun ajaran sebelumnya (yang masih siswa aktif). Jabatan pengurus tidak ikut. */
    public function copyMembers(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $year = $this->svc->year();
        $last = ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', '<', $year)->max('academic_year');
        abort_unless($last, 422, 'Belum ada anggota tahun ajaran sebelumnya.');
        $ids = ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $last)->pluck('student_id');
        $request->merge(['student_ids' => Student::query()->where('is_active', true)->whereIn('id', $ids)->pluck('id')->all(), 'nis' => null]);

        return $this->addMembers($request, $ekskul);
    }

    /** Guru menunjuk pengurus siswa (koordinator/wakil/…), izin mencatat, dan predikat rapor semester berjalan. */
    public function updateMember(Request $request, Extracurricular $ekskul, ExtracurricularMember $member): JsonResponse
    {
        $this->manage($request, $ekskul);
        abort_unless($member->extracurricular_id === $ekskul->id && $member->academic_year === $this->svc->year(), 404);
        $d = $request->validate([
            'role' => ['sometimes', 'nullable', Rule::in(array_keys(ExtracurricularMember::ROLES))],
            'can_record' => ['sometimes', 'boolean'],
            'grade' => ['sometimes', 'nullable', Rule::in(ExtracurricularMember::GRADES)],
        ]);
        if (array_key_exists('role', $d)) {
            if ($d['role'] === 'koordinator') {
                // Satu koordinator siswa per ekskul: koordinator lama turun jadi anggota.
                ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $member->academic_year)
                    ->where('role', 'koordinator')->whereKeyNot($member->id)->update(['role' => null, 'can_record' => false, 'role_assigned_at' => null]);
            }
            $member->role = $d['role'];
            $member->role_assigned_at = $d['role'] ? $this->svc->now()->toDateString() : null;
            if (! $d['role']) {
                $member->can_record = false;
            }
        }
        if (array_key_exists('can_record', $d)) {
            abort_if($d['can_record'] && ! $member->role, 422, 'Izin mencatat hanya untuk pengurus. Tetapkan jabatannya dulu.');
            $member->can_record = $d['can_record'];
        }
        if (array_key_exists('grade', $d)) {
            $g = $member->grades ?? [];
            $g[$this->svc->semester()] = $d['grade'];
            $member->grades = array_filter($g);
        }
        $member->save();

        return response()->json(['message' => 'Anggota diperbarui.']);
    }

    public function removeMember(Request $request, Extracurricular $ekskul, ExtracurricularMember $member): JsonResponse
    {
        $this->manage($request, $ekskul);
        abort_unless($member->extracurricular_id === $ekskul->id && $member->academic_year === $this->svc->year(), 404);
        $member->delete();

        return response()->json(['message' => 'Anggota dikeluarkan. Riwayat presensinya tetap tersimpan.']);
    }

    // ── Nilai rapor ──────────────────────────────────────────────────

    /** Info tab "Nilai Rapor": nama di master leger, kunci tenggat, waktu kirim terakhir, kolom per siswa. */
    private function legerInfo(Extracurricular $ekskul, \Illuminate\Support\Collection $members, string $sem): array
    {
        $school = $this->svc->school();
        $grade = Student::query()->with('classroom:id,grade')->whereIn('id', $members->keys())->get(['id', 'classroom_id'])->mapWithKeys(fn ($s) => [$s->id => (string) $s->classroom?->grade]);
        $cols = $this->svc->legerColumns($ekskul, $grade->unique()->values());

        return [
            'enabled' => \App\Support\Plan::allows($school->plan, 'leger'), 'lock' => $this->svc->legerLock(), 'deadline' => $school->setting('leger.deadline_print') ?: null,
            'name' => $ekskul->leger_name, 'names' => app(\App\Services\LegerService::class)->extraNames($school),
            'columns' => array_values(array_unique(array_filter($cols))), 'missing_grades' => array_map('strval', array_keys(array_filter($cols, fn ($c) => $c === null))),
            'sent_at' => $members->map(fn ($m) => $m->grades_sent[$sem]['at'] ?? null)->filter()->max(),
            'by_student' => $grade->map(fn ($g) => $cols[$g])->all(),
        ];
    }

    /** Koordinator mengirim predikat ke rapor: langsung berlaku. */
    public function sendGrades(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $r = $this->svc->sendGrades($ekskul, $request->user());

        return response()->json(['message' => $r['sent'].' nilai '.$ekskul->name.' masuk ke rapor.'.($r['unmatched'] ? ' '.$r['unmatched'].' nilai belum terkirim karena nama ekskul tidak ada di master leger tingkatnya.' : '')] + $r);
    }

    /** Nama kolom master leger untuk ekskul ini (kosong = dicocokkan otomatis). */
    public function saveLegerName(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $d = $request->validate(['name' => ['present', 'nullable', Rule::in(app(\App\Services\LegerService::class)->extraNames($this->svc->school()))]], ['name.in' => 'Nama itu tidak ada di master leger.']);
        $ekskul->forceFill(['leger_name' => $d['name'] ?: null])->save();

        return response()->json(['message' => $d['name'] ? 'Di rapor memakai nama '.$d['name'].'.' : 'Nama di rapor dicocokkan otomatis.']);
    }

    // ── QR statis ────────────────────────────────────────────────────

    public function qrSvg(Request $request, Extracurricular $ekskul): \Illuminate\Http\Response
    {
        $this->manage($request, $ekskul);

        return response($this->svc->qrSvg($this->svc->qrPayload($ekskul)), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function rotateQr(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $this->svc->rotateQr($ekskul);

        return response()->json(['message' => 'QR '.$ekskul->name.' diperbarui. QR lama tidak berlaku lagi — cetak QR baru.', 'qr' => ['payload' => $this->svc->qrPayload($ekskul)]]);
    }

    /** Siswa scan QR ekskul (atau mengetik kode di bawah QR). */
    public function scan(Request $request, DeviceBinding $devices): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $student = $request->user()->student;
        abort_unless($student, 403, 'Akun ini tidak terhubung ke data siswa.');
        $device = $devices->requireForScan($request->user(), $request);
        $a = $this->svc->scan($student, $d['code'], $request->ip(), $device);
        $s = $a->session()->with('extracurricular:id,name')->first();

        return response()->json([
            'message' => 'Hadir tercatat di '.$s->extracurricular->name.' (pertemuan ke-'.$s->number.'). Semangat!',
            'attendance' => ['status' => $a->status, 'time' => $a->checked_in_at?->setTimezone($this->svc->now()->timezone)->format('H:i'), 'ekskul' => $s->extracurricular->name, 'number' => $s->number],
        ]);
    }

    // ── Pertemuan (jurnal + presensi) ────────────────────────────────

    public function openSession(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $acc = $this->record($request, $ekskul);
        $d = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $d['date'] ?? $this->svc->now()->toDateString();
        // Pengurus siswa hanya boleh membuka pertemuan hari ini; mengisi mundur hanya guru/admin.
        abort_if($acc === 'recorder' && $date !== $this->svc->now()->toDateString(), 403, 'Pengurus hanya bisa membuka pertemuan hari ini.');
        $s = $this->svc->open($ekskul, $date, $request->user());

        return response()->json(['message' => 'Pertemuan ke-'.$s->number.' dibuka. Anggota bisa scan QR sekarang.', 'session' => $this->presentSession($s)], 201);
    }

    public function session(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $e = $session->extracurricular;
        $acc = $this->allow($request, $e);
        $att = $session->attendances()->get()->keyBy('student_id');
        $tz = $this->svc->now()->timezone;
        $rows = $this->svc->memberStudents($e, $session->academic_year)->map(fn (Student $s) => [
            'student' => ['id' => $s->id, 'nis' => $s->nis, 'name' => $s->name, 'classroom' => $s->classroom?->name],
            'status' => $att[$s->id]->status ?? null, 'method' => $att[$s->id]->method ?? null, 'note' => $att[$s->id]->note ?? null,
            'time' => isset($att[$s->id]) ? $att[$s->id]->checked_in_at?->setTimezone($tz)->format('H:i') : null,
            'recorded_name' => $att[$s->id]->recorded_name ?? null,
        ]);
        if (! $this->svc->canRecord($acc)) {
            $me = $request->user()->student?->id;
            $rows = $rows->filter(fn ($r) => $r['student']['id'] === $me);
        }

        return response()->json([
            'session' => $this->presentSession($session) + ['photo_url' => $this->files->url($session->photo_path)],
            'ekskul' => $this->present($e), 'can_record' => $this->svc->canRecord($acc), 'can_manage' => $this->svc->canManage($acc),
            'rows' => $rows->values(),
        ]);
    }

    public function updateSession(Request $request, ExtracurricularSession $session, StoredUpload $upload): JsonResponse
    {
        $acc = $this->record($request, $session->extracurricular);
        $this->editable($session, $acc);
        $d = $request->validate([
            'starts_at' => ['nullable', 'date_format:H:i'], 'ends_at' => ['nullable', 'date_format:H:i'], 'place' => ['nullable', 'string', 'max:120'],
            'topic' => ['nullable', 'string', 'max:190'], 'objective' => ['nullable', 'string', 'max:2000'], 'method' => ['nullable', 'string', 'max:190'],
            'activity' => ['nullable', 'string', 'max:4000'], 'result' => ['nullable', 'string', 'max:2000'], 'obstacle' => ['nullable', 'string', 'max:2000'],
            'follow_up' => ['nullable', 'string', 'max:2000'], 'photo' => ['nullable', 'file', 'max:8192'],
        ], [], ['topic' => 'materi', 'activity' => 'uraian aktivitas', 'result' => 'hasil']);
        if (! empty($d['photo'])) {
            $old = $session->photo_path;
            $d['photo_path'] = $upload->store($d['photo'], 'ekskul/'.$session->extracurricular_id, 2 * 1024 * 1024, 1600)['path'];
            $this->files->delete($old);
        }
        unset($d['photo']);
        $session->update($d);

        return response()->json(['message' => 'Jurnal pertemuan disimpan.', 'session' => $this->presentSession($session)]);
    }

    /** Presensi manual: rows = [{student_id, status H/I/S/A, note}]. */
    public function saveAttendance(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $acc = $this->record($request, $session->extracurricular);
        $this->editable($session, $acc);
        $d = $request->validate(['rows' => ['required', 'array', 'max:500'], 'rows.*.student_id' => ['required', 'integer'],
            'rows.*.status' => ['required', Rule::in(array_keys(ExtracurricularAttendance::STATUSES))], 'rows.*.note' => ['nullable', 'string', 'max:190']]);
        $members = ExtracurricularMember::query()->active()->where('extracurricular_id', $session->extracurricular_id)->where('academic_year', $session->academic_year)->pluck('student_id')->flip();
        $u = $request->user();
        DB::transaction(function () use ($d, $session, $members, $u) {
            foreach ($d['rows'] as $r) {
                if (! isset($members[$r['student_id']])) {
                    continue;
                }
                $a = ExtracurricularAttendance::query()->firstOrNew(['extracurricular_session_id' => $session->id, 'student_id' => $r['student_id']]);
                // Hadir lewat scan QR tidak ditimpa bila status tidak berubah (jam check-in tetap).
                if ($a->exists && $a->status === $r['status'] && ($r['note'] ?? null) === $a->note) {
                    continue;
                }
                $a->fill(['status' => $r['status'], 'note' => $r['note'] ?? null, 'recorded_by' => $u->id, 'recorded_name' => $u->name]);
                if (! $a->exists || $a->isDirty('status')) {
                    $a->method = 'manual';
                    $a->checked_in_at = $r['status'] === 'H' ? ($a->checked_in_at ?? now()) : null;
                }
                $a->save();
            }
        });

        return response()->json(['message' => 'Presensi disimpan.']);
    }

    /** Selesai: anggota yang belum tercatat jadi Alpa; scan QR ditutup. */
    public function closeSession(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $acc = $this->record($request, $session->extracurricular);
        $this->editable($session, $acc);
        $this->svc->close($session, $request->user());

        return response()->json(['message' => 'Pertemuan ditutup. Anggota yang belum presensi dicatat Alpa.']);
    }

    public function reopenSession(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $this->manage($request, $session->extracurricular);
        abort_if($session->status === ExtracurricularSession::VALID, 422, 'Batalkan validasi dulu.');
        $session->forceFill(['status' => ExtracurricularSession::OPEN, 'closed_at' => null])->save();

        return response()->json(['message' => 'Pertemuan dibuka lagi. Anggota bisa scan QR.']);
    }

    /** Validasi guru (pengganti "Paraf Guru"): mengunci jurnal & presensi. Pertemuan yang masih dibuka ditutup dulu. */
    public function validateSession(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $this->manage($request, $session->extracurricular);
        if ($session->status === ExtracurricularSession::OPEN) {
            $this->svc->close($session, $request->user());
        }
        abort_if(! $session->refresh()->topic, 422, 'Isi materi/topik jurnal dulu sebelum validasi.');
        $session->forceFill(['status' => ExtracurricularSession::VALID, 'validated_by' => $request->user()->id, 'validated_at' => now()])->save();

        return response()->json(['message' => 'Pertemuan ke-'.$session->number.' tervalidasi.']);
    }

    public function unvalidateSession(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $this->manage($request, $session->extracurricular);
        $session->forceFill(['status' => ExtracurricularSession::DONE, 'validated_by' => null, 'validated_at' => null])->save();

        return response()->json(['message' => 'Validasi dibatalkan. Jurnal & presensi bisa diubah lagi.']);
    }

    public function destroySession(Request $request, ExtracurricularSession $session): JsonResponse
    {
        $this->manage($request, $session->extracurricular);
        abort_if($session->status === ExtracurricularSession::VALID, 422, 'Pertemuan tervalidasi tidak bisa dihapus. Batalkan validasi dulu.');
        $e = $session->extracurricular;
        $this->files->delete($session->photo_path);
        $session->delete();
        $this->svc->renumber($e, $session->academic_year);

        return response()->json(['message' => 'Pertemuan dihapus.']);
    }

    // ── Evaluasi & rekap ─────────────────────────────────────────────

    public function saveEvaluation(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $this->manage($request, $ekskul);
        $d = $request->validate(array_fill_keys(ExtracurricularEvaluation::FIELDS, ['nullable', 'string', 'max:3000']));
        ExtracurricularEvaluation::query()->updateOrCreate(
            ['extracurricular_id' => $ekskul->id, 'academic_year' => $this->svc->year(), 'semester' => $this->svc->semester()],
            $d + ['updated_by' => $request->user()->id]
        );

        return response()->json(['message' => 'Evaluasi semester '.$this->svc->semester().' disimpan.']);
    }

    /** Ekspor Excel satu ekskul, format mengikuti template sekolah: Jurnal, Kehadiran, Rekap, Evaluasi. */
    public function export(Request $request, Extracurricular $ekskul): BinaryFileResponse
    {
        $this->manage($request, $ekskul);
        $year = $this->svc->year();
        $tz = $this->svc->now()->timezone;
        $sessions = ExtracurricularSession::query()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->with('validator:id,name')
            ->withCount(['attendances as hadir' => fn ($q) => $q->where('status', 'H')])->orderBy('date')->get();
        $tmp = tempnam(sys_get_temp_dir(), 'eks').'.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer;
        $w->openToFile($tmp);
        $bold = (new \OpenSpout\Common\Entity\Style\Style)->setFontBold();
        $row = fn (array $v, $s = null) => $w->addRow(\OpenSpout\Common\Entity\Row::fromValues($v, $s));
        $title = fn (string $t) => [$row([$t.' · '.mb_strtoupper($ekskul->name).' ('.$ekskul->code.')'], $bold), $row(['Tahun ajaran '.$year.' · Guru koordinator: '.($ekskul->teacher?->name ?? '-')]), $row([])];

        $w->getCurrentSheet()->setName('Jurnal Kegiatan');
        $title('JURNAL KEGIATAN');
        $row(['Tanggal', 'Semester', 'Pertemuan Ke-', 'Waktu', 'Tempat', 'Materi / Topik', 'Tujuan Kegiatan', 'Metode', 'Uraian Aktivitas', 'Hasil / Capaian', 'Kendala', 'Tindak Lanjut', 'Jumlah Peserta Hadir', 'Dokumentasi', 'Status', 'Divalidasi oleh'], $bold);
        foreach ($sessions as $s) {
            $row([$s->date->format('d-m-Y'), $s->semester, $s->number, trim(($s->starts_at ?? '').'–'.($s->ends_at ?? ''), '–'), (string) $s->place, (string) $s->topic, (string) $s->objective,
                (string) $s->method, (string) $s->activity, (string) $s->result, (string) $s->obstacle, (string) $s->follow_up, $s->hadir, $s->photo_path ? 'Ada foto (lihat di aplikasi)' : '',
                ucfirst($s->status), $s->validator?->name ?? '']);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('Kehadiran');
        $title('DAFTAR KEHADIRAN');
        $row(['Tanggal', 'Pertemuan Ke-', 'NIS', 'Nama Siswa', 'Kelas', 'Status Kehadiran', 'Waktu Check-in', 'Cara', 'Catatan', 'Dicatat Oleh', 'Validasi Guru'], $bold);
        $att = ExtracurricularAttendance::query()->whereIn('extracurricular_session_id', $sessions->pluck('id'))->with('student.classroom:id,name')->get()->groupBy('extracurricular_session_id');
        foreach ($sessions as $s) {
            foreach (($att[$s->id] ?? collect())->sortBy(fn ($a) => $a->student?->name) as $a) {
                $row([$s->date->format('d-m-Y'), $s->number, (string) $a->student?->nis, (string) $a->student?->name, (string) $a->student?->classroom?->name,
                    ExtracurricularAttendance::STATUSES[$a->status], $a->checked_in_at?->setTimezone($tz)->format('H:i') ?? '', ['qr' => 'Scan QR', 'manual' => 'Manual', 'auto' => 'Otomatis'][$a->method] ?? $a->method,
                    (string) $a->note, (string) $a->recorded_name, $s->status === ExtracurricularSession::VALID ? 'Ya' : '']);
            }
        }

        $w->addNewSheetAndMakeItCurrent()->setName('Rekap Kehadiran');
        $title('REKAP KEHADIRAN SISWA');
        $row(['NIS', 'Nama Siswa', 'Kelas', 'Jabatan', 'Hadir', 'Izin', 'Sakit', 'Alpa', 'Total Pertemuan', '% Hadir', 'Predikat Gasal', 'Predikat Genap'], $bold);
        $grades = ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->pluck('grades', 'student_id');
        foreach ($this->svc->recap($ekskul, $year) as $r) {
            $g = $grades[$r['student']['id']] ?? [];
            $row([(string) $r['student']['nis'], $r['student']['name'], (string) $r['student']['classroom'], ExtracurricularMember::ROLES[$r['role']] ?? '',
                $r['H'], $r['I'], $r['S'], $r['A'], $r['total'], $r['percent'] ?? '', $g['Gasal'] ?? '', $g['Genap'] ?? '']);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('Evaluasi Ekskul');
        $title('EVALUASI & CATATAN');
        $row(['Periode', 'Jumlah Pertemuan', 'Target Kegiatan', 'Capaian Kegiatan', 'Partisipasi Siswa', 'Prestasi / Produk', 'Kendala Umum', 'Rekomendasi / Tindak Lanjut'], $bold);
        foreach (ExtracurricularEvaluation::query()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->orderBy('semester')->get() as $ev) {
            $row([$ev->semester.' '.$year, $sessions->where('semester', $ev->semester)->count(), (string) $ev->target, (string) $ev->achievement, (string) $ev->participation,
                (string) $ev->accomplishment, (string) $ev->obstacle, (string) $ev->recommendation]);
        }
        $w->close();

        return response()->download($tmp, 'Ekskul_'.preg_replace('/[^A-Za-z0-9_-]+/', '_', $ekskul->name).'_'.str_replace('/', '-', $year).'.xlsx')->deleteFileAfterSend();
    }

    /** Ringkasan ekskul untuk siswa yang login (dipakai halaman Ekskul siswa & tombol scan). */
    public function mine(Request $request): JsonResponse
    {
        $s = $request->user()->student;
        abort_unless($s, 403);
        $year = $this->svc->year();
        $today = $this->svc->now();
        $mem = ExtracurricularMember::query()->active()->with('extracurricular.teacher:id,name')->where('student_id', $s->id)->where('academic_year', $year)->get();

        return response()->json(['year' => $year, 'semester' => $this->svc->semester(), 'items' => $mem->filter(fn ($m) => $m->extracurricular)->map(function ($m) use ($year, $s, $today) {
            $e = $m->extracurricular;
            $r = collect($this->svc->recap($e, $year))->firstWhere('student.id', $s->id) ?? [];
            $sess = ExtracurricularSession::query()->where('extracurricular_id', $e->id)->whereDate('date', $today->toDateString())->first();
            $mine = $sess ? ExtracurricularAttendance::query()->where('extracurricular_session_id', $sess->id)->where('student_id', $s->id)->first() : null;

            return $this->present($e) + [
                'member_id' => $m->id, 'role' => $m->role, 'can_record' => (bool) ($m->can_record && $m->role),
                'recap' => array_intersect_key($r, array_flip(['H', 'I', 'S', 'A', 'total', 'percent'])),
                'today' => [
                    'session' => $sess ? $this->presentSession($sess) : null, 'status' => $mine?->status,
                    'scan_open' => $sess ? $sess->status === ExtracurricularSession::OPEN : $e->isActive() && $this->svc->withinSchedule($e, $today),
                ],
            ];
        })->values()]);
    }

    /** Pantauan admin: semua ekskul tahun berjalan (jumlah anggota, pertemuan, % hadir, pertemuan belum divalidasi). */
    public function overview(Request $request): JsonResponse
    {
        $year = $this->svc->year();
        $pending = ExtracurricularSession::query()->where('academic_year', $year)->where('status', '!=', ExtracurricularSession::VALID)
            ->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');
        $evals = ExtracurricularEvaluation::query()->where('academic_year', $year)->where('semester', $this->svc->semester())->pluck('extracurricular_id')->flip();
        $data = $this->index($request)->getData(true);
        $data['items'] = array_map(fn ($i) => $i + ['unvalidated' => (int) ($pending[$i['id']] ?? 0), 'has_evaluation' => isset($evals[$i['id']])], $data['items']);

        return response()->json($data);
    }

    // ── Pendaftaran oleh siswa (maks. 3) & ACC guru pembina ─────────

    /** Daftar ekskul aktif yang bisa dipilih siswa + status pendaftarannya. */
    public function catalog(Request $request): JsonResponse
    {
        $s = $request->user()->student;
        abort_unless($s, 403);
        $year = $this->svc->year();
        $mine = ExtracurricularMember::query()->where('student_id', $s->id)->where('academic_year', $year)->get()->keyBy('extracurricular_id');
        $filled = ExtracurricularMember::query()->active()->where('academic_year', $year)->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');
        $used = $mine->whereIn('status', [ExtracurricularMember::ACTIVE, ExtracurricularMember::PENDING])->count();

        return response()->json([
            'year' => $year, 'max' => ExtracurricularMember::MAX_PER_STUDENT, 'used' => $used,
            'items' => Extracurricular::query()->with('teacher:id,name')->where('status', 'aktif')->orderBy('name')->get()->map(fn ($e) => $this->present($e) + [
                'members' => (int) ($filled[$e->id] ?? 0),
                'full' => $e->quota && ($filled[$e->id] ?? 0) >= $e->quota,
                'my_status' => $mine[$e->id]->status ?? null, 'my_note' => $mine[$e->id]->decision_note ?? null,
            ])->values(),
        ]);
    }

    public function register(Request $request, Extracurricular $ekskul, \App\Services\Notify\Notifier $notifier): JsonResponse
    {
        $s = $request->user()->student;
        abort_unless($s, 403);
        abort_unless($ekskul->isActive(), 422, 'Ekskul ini sedang tidak menerima pendaftaran.');
        abort_unless($ekskul->teacher_id, 422, 'Ekskul ini belum punya guru pembina. Hubungi admin sekolah.');
        $year = $this->svc->year();
        $m = DB::transaction(function () use ($s, $ekskul, $year) {
            $mine = ExtracurricularMember::query()->where('student_id', $s->id)->where('academic_year', $year)->lockForUpdate()->get();
            $cur = $mine->firstWhere('extracurricular_id', $ekskul->id);
            if ($cur && in_array($cur->status, [ExtracurricularMember::ACTIVE, ExtracurricularMember::PENDING], true)) {
                abort(422, $cur->status === ExtracurricularMember::ACTIVE ? 'Kamu sudah menjadi anggota '.$ekskul->name.'.' : 'Pendaftaranmu sedang menunggu ACC pembina.');
            }
            if ($mine->whereIn('status', [ExtracurricularMember::ACTIVE, ExtracurricularMember::PENDING])->count() >= ExtracurricularMember::MAX_PER_STUDENT) {
                abort(422, 'Maksimal '.ExtracurricularMember::MAX_PER_STUDENT.' ekskul. Batalkan salah satu pendaftaran dulu.');
            }
            if ($ekskul->quota && ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $year)->count() >= $ekskul->quota) {
                abort(422, 'Kuota '.$ekskul->name.' sudah penuh.');
            }
            $m = $cur ?? new ExtracurricularMember(['extracurricular_id' => $ekskul->id, 'student_id' => $s->id, 'academic_year' => $year]);
            $m->fill(['status' => ExtracurricularMember::PENDING, 'requested_at' => now(), 'decided_by' => null, 'decided_at' => null, 'decision_note' => null,
                'role' => null, 'can_record' => false])->save();

            return $m;
        });
        if ($u = $ekskul->teacher?->user) {
            rescue(fn () => $notifier->send([$u], 'ekskul', 'Pendaftar baru '.$ekskul->name, $s->name.' ('.($s->classroom?->name ?? '-').') menunggu ACC Anda.', '#/ekskul?id='.$ekskul->id.'&tab=anggota'));
        }

        return response()->json(['message' => 'Pendaftaran '.$ekskul->name.' terkirim. Tunggu ACC guru pembina.', 'status' => $m->status], 201);
    }

    /** Siswa membatalkan pendaftaran yang belum di-ACC. */
    public function cancelRegistration(Request $request, Extracurricular $ekskul): JsonResponse
    {
        $s = $request->user()->student;
        abort_unless($s, 403);
        $m = ExtracurricularMember::query()->where('extracurricular_id', $ekskul->id)->where('student_id', $s->id)->where('academic_year', $this->svc->year())->first();
        abort_unless($m && $m->status !== ExtracurricularMember::ACTIVE, 422, 'Kamu sudah anggota. Untuk keluar, hubungi guru pembina.');
        $m->delete();

        return response()->json(['message' => 'Pendaftaran '.$ekskul->name.' dibatalkan.']);
    }

    /** Guru pembina meng-ACC pendaftar (cek kuota & batas 3 ekskul). */
    public function approve(Request $request, Extracurricular $ekskul, ExtracurricularMember $member, \App\Services\Notify\Notifier $notifier): JsonResponse
    {
        $this->manage($request, $ekskul);
        abort_unless($member->extracurricular_id === $ekskul->id && $member->academic_year === $this->svc->year(), 404);
        abort_unless($member->status === ExtracurricularMember::PENDING, 422, 'Pendaftaran ini sudah diproses.');
        if ($ekskul->quota && ExtracurricularMember::query()->active()->where('extracurricular_id', $ekskul->id)->where('academic_year', $member->academic_year)->count() >= $ekskul->quota) {
            abort(422, 'Kuota '.$ekskul->name.' sudah penuh ('.$ekskul->quota.' siswa).');
        }
        abort_if($this->fullStudents(collect([$member->student_id]), $member->academic_year)->isNotEmpty(), 422, 'Siswa ini sudah aktif di '.ExtracurricularMember::MAX_PER_STUDENT.' ekskul.');
        $member->forceFill(['status' => ExtracurricularMember::ACTIVE, 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => null])->save();
        $this->notifyStudent($notifier, $member, 'Pendaftaran '.$ekskul->name.' diterima', 'Selamat, kamu resmi anggota '.$ekskul->name.'. Jadwal: '.$ekskul->scheduleText().'.');

        return response()->json(['message' => 'Pendaftar diterima menjadi anggota.']);
    }

    public function reject(Request $request, Extracurricular $ekskul, ExtracurricularMember $member, \App\Services\Notify\Notifier $notifier): JsonResponse
    {
        $this->manage($request, $ekskul);
        abort_unless($member->extracurricular_id === $ekskul->id && $member->academic_year === $this->svc->year(), 404);
        abort_unless($member->status === ExtracurricularMember::PENDING, 422, 'Pendaftaran ini sudah diproses.');
        $d = $request->validate(['note' => ['nullable', 'string', 'max:190']]);
        $member->forceFill(['status' => ExtracurricularMember::REJECTED, 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $d['note'] ?? null])->save();
        $this->notifyStudent($notifier, $member, 'Pendaftaran '.$ekskul->name.' belum diterima', $d['note'] ?? 'Kamu bisa memilih ekskul lain.');

        return response()->json(['message' => 'Pendaftar ditolak.']);
    }

    /** Beri tahu guru yang baru ditunjuk sebagai pembina/koordinator ekskul (lonceng + push). */
    private function notifyCoach(Extracurricular $e): void
    {
        $u = $e->teacher_id ? Teacher::query()->with('user')->find($e->teacher_id)?->user : null;
        if ($u) {
            rescue(fn () => app(\App\Services\Notify\Notifier::class)->send([$u], 'ekskul', 'Anda pembina '.$e->name,
                'Admin menunjuk Anda sebagai guru pembina/koordinator '.$e->name.'. Menu Ekstrakurikuler kini tampil di aplikasi Guru.', '#/ekskul?id='.$e->id));
        }
    }

    private function notifyStudent($notifier, ExtracurricularMember $m, string $title, string $body): void
    {
        $u = Student::query()->with('user')->find($m->student_id)?->user;
        if ($u) {
            rescue(fn () => $notifier->send([$u], 'ekskul', $title, $body, '#/ekskul'));
        }
    }

    /** Siswa yang sudah aktif di batas maksimal ekskul (tahun ajaran tsb). */
    private function fullStudents(\Illuminate\Support\Collection $ids, string $year): \Illuminate\Support\Collection
    {
        return ExtracurricularMember::query()->active()->whereIn('student_id', $ids)->where('academic_year', $year)
            ->selectRaw('student_id, count(*) n')->groupBy('student_id')->having('n', '>=', ExtracurricularMember::MAX_PER_STUDENT)->pluck('student_id');
    }

    // ── Admin: rekap jurnal semua ekskul ─────────────────────────────

    private function journalQuery(Request $request)
    {
        $d = $request->validate(['ekskul_id' => ['nullable', 'integer'], 'month' => ['nullable', 'date_format:Y-m'], 'status' => ['nullable', Rule::in(['dibuka', 'selesai', 'tervalidasi'])]]);

        return ExtracurricularSession::query()->with(['extracurricular:id,name,code,teacher_id', 'extracurricular.teacher:id,name', 'validator:id,name'])
            ->withCount(['attendances as hadir' => fn ($q) => $q->where('status', 'H'), 'attendances as tercatat'])
            ->where('academic_year', $this->svc->year())
            ->when($d['ekskul_id'] ?? null, fn ($q, $v) => $q->where('extracurricular_id', $v))
            ->when($d['month'] ?? null, fn ($q, $v) => $q->whereBetween('date', [$v.'-01', \Carbon\CarbonImmutable::parse($v.'-01')->endOfMonth()->toDateString()]))
            ->when($d['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('date')->orderBy('extracurricular_id');
    }

    public function journals(Request $request): JsonResponse
    {
        $rows = $this->journalQuery($request)->limit(500)->get();

        return response()->json([
            'year' => $this->svc->year(),
            'summary' => ['sessions' => $rows->count(), 'validated' => $rows->where('status', 'tervalidasi')->count(), 'empty_journal' => $rows->filter(fn ($s) => ! $s->topic)->count(),
                'hadir' => $rows->sum('hadir'), 'tercatat' => $rows->sum('tercatat')],
            'items' => $rows->map(fn ($s) => $this->presentSession($s) + ['ekskul' => ['id' => $s->extracurricular->id, 'name' => $s->extracurricular->name, 'code' => $s->extracurricular->code],
                'teacher' => $s->extracurricular->teacher?->name, 'hadir' => $s->hadir, 'tercatat' => $s->tercatat, 'validator' => $s->validator?->name])->values(),
            'ekskul' => Extracurricular::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function journalsExport(Request $request): BinaryFileResponse
    {
        $rows = $this->journalQuery($request)->get();
        $tmp = tempnam(sys_get_temp_dir(), 'ejr').'.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer;
        $w->openToFile($tmp);
        $bold = (new \OpenSpout\Common\Entity\Style\Style)->setFontBold();
        $row = fn (array $v, $st = null) => $w->addRow(\OpenSpout\Common\Entity\Row::fromValues($v, $st));
        $w->getCurrentSheet()->setName('Rekap Jurnal');
        $row(['REKAP JURNAL KEGIATAN EKSTRAKURIKULER'], $bold);
        $row(['Tahun ajaran '.$this->svc->year().' · dicetak '.$this->svc->now()->locale('id')->translatedFormat('j F Y H:i')]);
        $row([]);
        $row(['Tanggal', 'Kode', 'Ekskul', 'Guru Pembina', 'Semester', 'Pertemuan Ke-', 'Materi / Topik', 'Uraian Aktivitas', 'Hasil / Capaian', 'Kendala', 'Tindak Lanjut', 'Hadir', 'Tercatat', 'Status', 'Divalidasi oleh'], $bold);
        foreach ($rows as $s) {
            $row([$s->date->format('d-m-Y'), $s->extracurricular->code, $s->extracurricular->name, (string) $s->extracurricular->teacher?->name, $s->semester, $s->number,
                (string) $s->topic, (string) $s->activity, (string) $s->result, (string) $s->obstacle, (string) $s->follow_up, $s->hadir, $s->tercatat, ucfirst($s->status), (string) $s->validator?->name]);
        }
        $w->close();

        return response()->download($tmp, 'Rekap_Jurnal_Ekskul_'.str_replace('/', '-', $this->svc->year()).'.xlsx')->deleteFileAfterSend();
    }

    // ── bantuan ──

    private function allow(Request $request, Extracurricular $e): string
    {
        $acc = $this->svc->access($request->user(), $e);
        abort_unless($acc, 404);

        return $acc;
    }

    private function manage(Request $request, Extracurricular $e): string
    {
        $acc = $this->allow($request, $e);
        abort_unless($this->svc->canManage($acc), 403, 'Hanya guru koordinator ekskul ini atau admin.');

        return $acc;
    }

    private function record(Request $request, Extracurricular $e): string
    {
        $acc = $this->allow($request, $e);
        abort_unless($this->svc->canRecord($acc), 403, 'Kamu belum diberi izin mencatat oleh guru koordinator.');

        return $acc;
    }

    private function editable(ExtracurricularSession $s, string $acc): void
    {
        abort_if($s->status === ExtracurricularSession::VALID, 422, 'Pertemuan sudah divalidasi guru. Minta guru membatalkan validasi untuk mengubah.');
        abort_if($acc === 'recorder' && $s->academic_year !== $this->svc->year(), 403);
    }

    private function validateMaster(Request $request, ?Extracurricular $e = null): array
    {
        $req = $e ? 'sometimes' : 'required';
        $d = $request->validate([
            'code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('extracurriculars', 'code')->where('school_id', $e?->school_id ?? app(\App\Tenancy\TenantContext::class)->id())->ignore($e?->id)],
            'name' => [$req, 'string', 'max:80'], 'category' => ['nullable', 'string', 'max:40'],
            'day' => ['nullable', 'integer', 'between:1,7'], 'starts_at' => ['nullable', 'date_format:H:i'], 'ends_at' => ['nullable', 'date_format:H:i', 'after:starts_at'],
            'location' => ['nullable', 'string', 'max:120'], 'quota' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->where('school_id', app(\App\Tenancy\TenantContext::class)->id())],
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])], 'require_wifi' => ['sometimes', 'boolean'], 'notes' => ['nullable', 'string', 'max:500'],
        ], ['code.unique' => 'Kode ekskul sudah dipakai.', 'ends_at.after' => 'Jam selesai harus setelah jam mulai.'], ['name' => 'nama ekskul', 'teacher_id' => 'guru koordinator']);
        if (isset($d['code'])) {
            $d['code'] = mb_strtoupper($d['code']);
        }
        if (array_key_exists('code', $d) && $d['code'] === null) {
            unset($d['code']);
        }

        return $d;
    }

    private function hm(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('H:i');
        }
        if (is_numeric($v) && $v < 1) { // pecahan hari dari Excel
            $m = (int) round($v * 1440);

            return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        }

        return preg_match('/^(\d{1,2})[.:](\d{2})/', (string) $v, $m) ? sprintf('%02d:%02d', (int) $m[1], (int) $m[2]) : null;
    }

    private function present(Extracurricular $e): array
    {
        return [
            'id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'category' => $e->category, 'day' => $e->day, 'day_name' => Extracurricular::DAYS[$e->day] ?? null,
            'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at, 'schedule' => $e->scheduleText(), 'location' => $e->location, 'quota' => $e->quota,
            'teacher' => $e->teacher ? ['id' => $e->teacher->id, 'name' => $e->teacher->name] : null, 'teacher_assigned_at' => $e->teacher_assigned_at?->toDateString(),
            'status' => $e->status, 'require_wifi' => $e->require_wifi, 'notes' => $e->notes,
        ];
    }

    private function presentSession(ExtracurricularSession $s): array
    {
        return $s->only(['id', 'extracurricular_id', 'academic_year', 'semester', 'number', 'starts_at', 'ends_at', 'place', 'topic', 'objective', 'method', 'activity', 'result', 'obstacle', 'follow_up', 'status'])
            + ['date' => $s->date->toDateString(), 'has_photo' => (bool) $s->photo_path, 'validated_at' => $s->validated_at?->toIso8601String()];
    }
}
