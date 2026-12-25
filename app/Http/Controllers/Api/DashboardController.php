<?php

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\AssignmentDone;
use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Timetable;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ringkasan dashboard PWA sesuai peran. */
class DashboardController extends Controller
{
    public function __invoke(Request $request, TenantContext $tenant, Timetable $tt): JsonResponse
    {
        $school = $tenant->get();
        $now = $school->localNow();
        $today = $now->toDateString();
        $u = $request->user();
        // Siswa: libur per tingkat (PKL/ujian) kelasnya ikut dihitung.
        $grade = $u->role === Role::Student && $u->student?->classroom?->grade !== null ? (string) $u->student->classroom->grade : null;
        $holiday = $school->holidayOn($now, $grade);
        $base = ['date' => $today, 'day' => $now->dayOfWeekIso, 'day_name' => Timetable::DAYS[$now->dayOfWeekIso], 'is_school_day' => $school->isSchoolDay($now, $grade),
            'holiday' => $holiday ? ['name' => $holiday['name'], 'end' => $holiday['end']] : null];

        if ($u->role === Role::Student) {
            $s = $u->student;
            $att = $s ? Attendance::query()->where('student_id', $s->id)->whereDate('date', $today)->first() : null;
            $done = AssignmentDone::query()->where('student_id', $s?->id ?? 0)->pluck('assignment_id');
            $pending = Assignment::query()->where('classroom_id', $s?->classroom_id ?? 0)->where('due_date', '>=', $now->subDays(7)->toDateString())
                ->whereNotIn('id', $done)->orderBy('due_date')->get(['id', 'subject', 'title', 'due_date', 'due_time']);

            return response()->json($base + [
                'attendance' => $att ? ['status' => $att->status->value, 'label' => $att->status->label(), 'time' => $att->scanned_at?->setTimezone($school->timezone)->format('H:i'), 'is_late' => $att->is_late] : null,
                'pending_tasks' => $pending->map(fn ($a) => ['id' => $a->id, 'subject' => $a->subject, 'title' => $a->title, 'due_date' => $a->due_date->format('Y-m-d'), 'due_time' => $a->dueHm()]),
                'today_lessons' => $s?->classroom && ! $holiday ? $tt->blocks($s->classroom, null, $now->dayOfWeekIso) : [],
            ]);
        }

        if ($u->role === Role::Teacher) {
            $t = $u->teacher;
            $blocks = $t ? $tt->blocks(null, $t) : collect();

            return response()->json($base + [
                'subject' => $t?->subject,
                'today_lessons' => $holiday ? [] : $blocks->where('day', $now->dayOfWeekIso)->values(),
                'hours_today' => $blocks->where('day', $now->dayOfWeekIso)->sum('period_count'),
                'hours_week' => $blocks->sum('period_count'),
                'homerooms' => $t ? $t->homeroomClassrooms()->orderBy('name')->get(['id', 'name']) : [],
                'my_classrooms' => $blocks->pluck('classroom')->filter()->unique('id')->sortBy('name')->values(),
                'ekskul' => $this->coordinatedEkskul($t, $school),
                'my_check_in' => ($ci = $t ? \App\Models\TeacherAttendance::query()->where('teacher_id', $t->id)->whereDate('date', $today)->first() : null)
                    ? $ci->checked_in_at->setTimezone($school->timezone)->format('H:i') : null,
                'my_class_entry' => $t ? (function ($b) {
                    $next = $b->first(fn ($x) => in_array($x['status'], ['belum', 'jadwal'], true));

                    return ['done' => $b->whereIn('status', ['hadir', 'telat'])->count(), 'total' => $b->count(), 'telat' => $b->where('status', 'telat')->count(),
                        'next' => $next ? ['classroom' => $next['classroom']['name'] ?? null, 'from' => $next['from'], 'period_start' => $next['period_start'], 'status' => $next['status']] : null];
                })(app(\App\Services\TeacherAttendanceService::class)->blocks($school, $now, $t)) : null,
            ]);
        }

        // Admin
        $students = Student::query()->where('is_active', true)->selectRaw('classroom_id, count(*) n')->groupBy('classroom_id')->pluck('n', 'classroom_id');
        $att = Attendance::query()->whereDate('date', $today)->selectRaw('classroom_id, status, count(*) n')->groupBy('classroom_id', 'status')->get();
        $per = Classroom::query()->orderBy('name')->get(['id', 'name'])->filter(fn ($c) => ($students[$c->id] ?? 0) > 0)->map(function ($c) use ($students, $att) {
            $row = ['id' => $c->id, 'name' => $c->name, 'total' => (int) $students[$c->id]];
            foreach (AttendanceStatus::cases() as $st) {
                $row[$st->value] = (int) $att->where('classroom_id', $c->id)->where('status', $st)->sum('n');
            }
            $row['belum'] = $row['total'] - $row['H'] - $row['S'] - $row['I'] - $row['A'];

            return $row;
        })->values();

        return response()->json($base + [
            'students' => (int) $students->sum(), 'teachers' => Teacher::query()->count(), 'classrooms' => Classroom::query()->count(),
            'present' => (int) $per->sum('H'), 'hours_today' => (int) Schedule::query()->where('day', $now->dayOfWeekIso)->sum('period_count'),
            'per_classroom' => $per,
            'teacher_attendance' => ($r = app(\App\Services\TeacherAttendanceService::class)->report($school, $now))['summary'],
            'teacher_rows' => collect($r['teachers'])->filter(fn ($x) => $x['blocks'] > 0)->values(),
        ]);
    }

    /**
     * Ekskul yang dibina guru ini (guru koordinator): jumlah anggota, pendaftar menunggu ACC, dan pertemuan belum divalidasi.
     * Ditampilkan di dashboard guru agar pendaftar baru tidak hanya terlihat di lonceng. Kosong bila paket tanpa fitur ekskul.
     */
    private function coordinatedEkskul(?Teacher $t, $school): array
    {
        if (! $t || ! \App\Support\Plan::allows($school->plan, 'ekskul')) {
            return [];
        }
        $list = \App\Models\Extracurricular::query()->where('teacher_id', $t->id)->where('status', 'aktif')->orderBy('name')->get(['id', 'name']);
        if ($list->isEmpty()) {
            return [];
        }
        $year = $school->currentAcademicYear();
        $ids = $list->pluck('id');
        $count = fn (string $status) => \App\Models\ExtracurricularMember::query()->whereIn('extracurricular_id', $ids)->where('academic_year', $year)
            ->where('status', $status)->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');
        $members = $count(\App\Models\ExtracurricularMember::ACTIVE);
        $pending = $count(\App\Models\ExtracurricularMember::PENDING);
        $unvalidated = \App\Models\ExtracurricularSession::query()->whereIn('extracurricular_id', $ids)->where('academic_year', $year)
            ->where('status', \App\Models\ExtracurricularSession::DONE)->selectRaw('extracurricular_id, count(*) n')->groupBy('extracurricular_id')->pluck('n', 'extracurricular_id');

        return $list->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'members' => (int) ($members[$e->id] ?? 0),
            'pending' => (int) ($pending[$e->id] ?? 0), 'unvalidated' => (int) ($unvalidated[$e->id] ?? 0)])->values()->all();
    }
}
