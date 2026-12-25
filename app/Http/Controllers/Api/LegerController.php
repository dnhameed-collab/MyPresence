<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\Student;
use App\Services\LegerService;
use App\Services\Platform\AuditLogger;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Leger rapor: master & distribusi (admin), pengisian (wali kelas), pantau baca-saja (admin). */
class LegerController extends Controller
{
    public function __construct(private LegerService $leger, private TenantContext $tenant, private AuditLogger $audit, private \App\Services\Grades\LegerIntegration $integration) {}

    private function canView(Request $r, Classroom $c): bool
    {
        $u = $r->user();

        return $u->role === Role::Admin || ($u->teacher && $c->homeroom_teacher_id === $u->teacher->id);
    }

    private function canEdit(Request $r, Classroom $c): bool
    {
        $u = $r->user();

        return $u->role === Role::Teacher && $u->teacher && $c->homeroom_teacher_id === $u->teacher->id && $this->leger->isActive($this->tenant->get(), $c);
    }

    public function index(Request $request): JsonResponse
    {
        $school = $this->tenant->get();
        $u = $request->user();
        $base = ['settings' => $this->leger->settings($school), 'term' => $this->leger->term($school), 'structure' => $this->leger->structure($school)];

        if ($u->role === Role::Admin) {
            return response()->json($base + ['classes' => $this->leger->classesForAdmin($school), 'grades' => $this->leger->gradesOverview($school)]);
        }
        $mine = Classroom::query()->where('homeroom_teacher_id', $u->teacher?->id ?? 0)->orderBy('name')->get();

        return response()->json($base + ['classes' => $mine->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'grade' => $c->grade,
            'active' => $this->leger->isActive($school, $c), 'distributed_at' => $this->leger->distribution($school, $c)?->distributed_at?->toIso8601String()])]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $d = $request->validate([
            'semester' => ['required', Rule::in(['Gasal', 'Genap'])], 'year' => ['nullable', 'regex:/^\d{4}\/\d{4}$/'],
            'principal_name' => ['nullable', 'string', 'max:120'], 'principal_nip' => ['nullable', 'string', 'max:40'], 'city' => ['nullable', 'string', 'max:60'],
            'report_date' => ['nullable', 'string', 'max:40'],
            'deadline_send' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'deadline_print' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:deadline_send'],
        ], ['year.regex' => 'Tahun ajaran ditulis seperti 2026/2027.'], ['year' => 'tahun ajaran']);
        $school = $this->tenant->get();
        $before = $school->currentSemester();
        $this->leger->saveSettings($school, $d);
        if ($before !== $school->currentSemester()) {
            $this->audit->log('term.changed', "Semester diganti: {$before} → {$school->currentSemester()} {$school->currentAcademicYear()} (dari Leger)", $school);
        }

        return response()->json(['message' => 'Pengaturan leger disimpan. Periode aktif: '.$school->currentTerm().' (berlaku juga untuk Daftar Nilai & CBT).']);
    }

    public function uploadMaster(Request $request): JsonResponse
    {
        $d = $request->validate(['file' => ['required', 'file', 'max:5120'], 'grade' => ['nullable', 'string', 'max:8']], [], ['file' => 'master leger', 'grade' => 'tingkat']);
        $grade = ($d['grade'] ?? '') !== '' ? $d['grade'] : null;
        $st = $this->leger->uploadMaster($this->tenant->get(), $d['file'], $grade);
        $where = $grade === null ? 'semua tingkat' : 'tingkat '.$grade;
        $this->audit->log('leger.master', "Master leger ($where) diganti: ".$d['file']->getClientOriginalName(), $this->tenant->get());

        return response()->json(['message' => ($grade === null ? 'Master leger diganti: ' : "Master rapor tingkat $grade diganti: ").count($st['subjects']).' mapel, '.count($st['extracurriculars']).' ekstrakurikuler.']);
    }

    public function resetMaster(Request $request): JsonResponse
    {
        $grade = $request->string('grade')->trim()->toString() ?: null;
        $this->leger->resetMaster($this->tenant->get(), $grade);

        return response()->json(['message' => $grade === null ? 'Master kembali ke struktur bawaan.' : "Master tingkat $grade dihapus; tingkat ini kembali memakai master umum sekolah."]);
    }

    public function distribute(Request $request): JsonResponse
    {
        $d = $request->validate(['classroom_id' => ['nullable', 'integer'], 'grade' => ['nullable', 'string', 'max:8']]);
        $school = $this->tenant->get();
        if (($d['grade'] ?? '') !== '' && empty($d['classroom_id'])) {
            $n = $this->leger->distributeMany($school, $d['grade']);
            $this->audit->log('leger.distributed', "Leger {$this->leger->term($school)} tingkat {$d['grade']} didistribusikan ke $n wali kelas", $school);

            return response()->json(['message' => $n ? "Leger tingkat {$d['grade']} didistribusikan ke $n wali kelas." : "Belum ada kelas tingkat {$d['grade']} yang punya wali kelas."]);
        }
        if (! empty($d['classroom_id'])) {
            $c = Classroom::query()->findOrFail($d['classroom_id']);
            $this->leger->distribute($school, $c);

            return response()->json(['message' => 'Leger kelas '.$c->name.' didistribusikan ke wali kelas.']);
        }
        $n = $this->leger->distributeMany($school);
        $this->audit->log('leger.distributed', "Leger {$this->leger->term($school)} didistribusikan ke $n wali kelas", $school);

        return response()->json(['message' => "Leger didistribusikan ke $n wali kelas."]);
    }

    public function withdraw(Classroom $classroom): JsonResponse
    {
        $this->leger->withdraw($this->tenant->get(), $classroom);

        return response()->json(['message' => 'Leger kelas '.$classroom->name.' ditarik.']);
    }

    public function sheet(Request $request, Classroom $classroom): JsonResponse
    {
        abort_unless($this->canView($request, $classroom), 403, 'Leger hanya untuk wali kelas ini atau admin.');
        $school = $this->tenant->get();
        $active = $this->leger->isActive($school, $classroom);
        abort_if($request->user()->role === Role::Teacher && ! $active, 403, 'Leger kelas ini belum didistribusikan admin.');

        return response()->json($this->leger->sheet($school, $classroom) + [
            'classroom' => ['id' => $classroom->id, 'name' => $classroom->name, 'grade' => $classroom->grade, 'phase' => $this->leger->phase($classroom)],
            'school' => ['name' => $school->name, 'address' => $school->address],
            'homeroom' => $classroom->homeroomTeacher?->name, 'editable' => $this->canEdit($request, $classroom), 'active' => $active,
            'integration' => $this->integration->sheetInfo($school, $classroom),
            'ekskul' => app(\App\Services\ExtracurricularService::class)->legerStatus($classroom),
            'can_review' => $this->integration->canReview($request->user(), $classroom) && ($request->user()->role === Role::Admin || $active),
        ]);
    }

    public function saveEntry(Request $request, Classroom $classroom, Student $student): JsonResponse
    {
        abort_unless($this->canEdit($request, $classroom), 403, 'Hanya wali kelas pada leger yang sudah didistribusikan.');
        $d = $request->validate(['scores' => ['sometimes', 'array'], 'competencies' => ['sometimes', 'array'], 'extras' => ['sometimes', 'array'], 'absences' => ['sometimes', 'array'],
            'co_curricular' => ['sometimes', 'nullable', 'max:60'], 'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'promotion' => ['sometimes', 'nullable', 'in:naik,tinggal']]);
        $this->leger->saveEntry($this->tenant->get(), $classroom, $student, $d, $request->user()->id, $this->integration->linkedColumns($this->tenant->get(), $classroom));
        $row = collect($this->leger->sheet($this->tenant->get(), $classroom)['rows']);

        return response()->json(['message' => 'Tersimpan.', 'ranks' => $row->map(fn ($r) => ['id' => $r['student']['id'], 'average' => $r['average'], 'sum' => $r['sum'], 'rank' => $r['rank']])]);
    }

    public function applyCompetency(Request $request, Classroom $classroom): JsonResponse
    {
        abort_unless($this->canEdit($request, $classroom), 403);
        $d = $request->validate(['subject' => ['required', 'integer', 'min:0']]);
        $n = $this->leger->applyCompetency($this->tenant->get(), $classroom, $d['subject'], $request->user()->id);

        return response()->json(['message' => "Teks siswa pertama diterapkan ke $n siswa."]);
    }

    /** Wali kelas / admin mengingatkan koordinator ekskul yang nilainya belum lengkap di kelas ini. */
    public function remindEkskul(Request $request, Classroom $classroom, \App\Models\Extracurricular $ekskul): JsonResponse
    {
        abort_unless($this->canView($request, $classroom), 403, 'Hanya wali kelas ini atau admin.');
        $u = $ekskul->loadMissing('teacher.user')->teacher?->user;
        abort_unless($u, 422, 'Ekskul '.$ekskul->name.' belum punya guru koordinator.');
        app(\App\Services\Notify\Notifier::class)->send([$u], 'ekskul', 'Nilai rapor '.$ekskul->name.' belum lengkap', 'Kelas '.$classroom->name.' menunggu nilai ekskul untuk rapor. Isi predikat lalu kirim ke rapor.', '#/ekskul?id='.$ekskul->id.'&tab=nilai');

        return response()->json(['message' => 'Pengingat dikirim ke '.$ekskul->teacher->name.'.']);
    }

    // ── Integrasi Daftar Nilai ───────────────────────────────────────

    public function acceptAll(Request $request, Classroom $classroom): JsonResponse
    {
        $this->authorizeReview($request, $classroom);
        $n = $this->integration->acceptAll($this->tenant->get(), $classroom, $request->user());

        return response()->json(['message' => $n ? "$n mapel diterima dan masuk leger." : 'Tidak ada nilai yang menunggu.']);
    }

    public function review(Request $request, \App\Models\LegerSubmission $submission, string $action): JsonResponse
    {
        $classroom = $submission->classroom;
        $this->authorizeReview($request, $classroom);
        $school = $this->tenant->get();
        $u = $request->user();
        $note = trim((string) ($request->validate(['note' => [$action === 'return' ? 'required' : 'nullable', 'string', 'max:500']], [], ['note' => 'catatan'])['note'] ?? ''));
        $msg = match ($action) {
            'accept' => [$this->integration->accept($school, $submission, $u), 'Nilai diterima dan masuk leger.'][1],
            'return' => [$this->integration->returnBack($school, $submission, $u, $note), 'Nilai dikembalikan ke guru dengan catatan.'][1],
            'approve-revision' => [$this->integration->approveRevision($school, $submission, $u), 'Revisi disetujui. Kolom dikosongkan sampai guru mengirim ulang.'][1],
            'reject-revision' => [$this->integration->rejectRevision($school, $submission, $u, $note), 'Permintaan revisi ditolak; nilai lama tetap berlaku.'][1],
        };

        return response()->json(['message' => $msg]);
    }

    private function authorizeReview(Request $request, Classroom $classroom): void
    {
        $u = $request->user();
        abort_unless($this->integration->canReview($u, $classroom), 403, 'Hanya wali kelas ini atau admin.');
        abort_if($u->role === Role::Teacher && ! $this->leger->isActive($this->tenant->get(), $classroom), 403, 'Leger kelas ini belum didistribusikan admin.');
    }

    public function mapping(Request $request): JsonResponse
    {
        $school = $this->tenant->get();
        $grade = $request->string('grade')->trim()->toString() ?: ($school->grades()[0] ?? '');

        return response()->json($this->integration->mappingView($school, $grade) + ['grades' => $school->grades()]);
    }

    public function saveMapping(Request $request): JsonResponse
    {
        $d = $request->validate(['grade' => ['required', 'string', 'max:8'], 'map' => ['present', 'array'], 'map.*' => ['nullable', 'string', 'max:160']]);
        $school = $this->tenant->get();
        $this->integration->saveMapping($school, $d['grade'], $d['map']);
        $this->audit->log('leger.mapping', "Pemetaan mapel Daftar Nilai → leger tingkat {$d['grade']} diperbarui", $school);

        return response()->json(['message' => 'Pemetaan mapel tingkat '.$d['grade'].' disimpan.'] + $this->integration->mappingView($school, $d['grade']));
    }

    public function monitor(Request $request): JsonResponse
    {
        $school = $this->tenant->get();
        $grade = $request->string('grade')->trim()->toString() ?: ($school->grades()[0] ?? '');

        return response()->json($this->integration->monitor($school, $grade) + ['grades' => $school->grades()]);
    }

    public function remind(Request $request): JsonResponse
    {
        $d = $request->validate(['grade' => ['nullable', 'string', 'max:8'], 'classroom_id' => ['nullable', 'integer']]);
        $n = $this->integration->remind($this->tenant->get(), ($d['grade'] ?? '') ?: null, $d['classroom_id'] ?? null);

        return response()->json(['message' => $n ? "Pengingat dikirim ke $n guru." : 'Semua guru sudah mengirim nilai.']);
    }
}
