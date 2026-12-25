<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Extracurricular;
use App\Models\ExtracurricularAttendance;
use App\Models\ExtracurricularMember;
use App\Models\ExtracurricularSession;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Models\UserDevice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ekstrakurikuler.
 *
 * Hak akses (alur dari template sekolah):
 *  - admin     : semua ekskul — master, guru koordinator, pantau & rekap.
 *  - guru      : ekskul yang ia koordinatori — anggota, pengurus siswa, jurnal, presensi, validasi, evaluasi, nilai rapor, QR.
 *  - pencatat  : siswa pengurus yang diberi izin guru (can_record) — buka pertemuan, isi jurnal & presensi; TIDAK bisa memvalidasi.
 *  - anggota   : lihat ekskul & rekap sendiri, scan QR.
 *
 * QR presensi STATIS per ekskul ("MPE-{id}-{kode 8}"): dicetak & dibawa/ditempel di lokasi kegiatan, bisa diperbarui
 * (QR lama langsung tidak berlaku). Karena QR bisa difoto, scan hanya diterima:
 *  - dari akun anggota ekskul tsb (tahun ajaran berjalan) & HP terdaftar,
 *  - saat pertemuan hari itu DIBUKA, atau pada jam jadwal ekskul hari itu (30 menit sebelum mulai s.d. selesai;
 *    pertemuan dibuat otomatis oleh scan pertama),
 *  - opsional: dari WiFi sekolah (require_wifi per ekskul).
 */
class ExtracurricularService
{
    public const EARLY_MINUTES = 30;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private SchoolNetwork $network) {}

    // ── QR statis ────────────────────────────────────────────────────

    public function qrCode(Extracurricular $e): string
    {
        $bytes = hex2bin(substr(hash_hmac('sha256', $e->school_id.'|eks|'.$e->id, $e->qr_secret.'|'.config('app.key')), 0, 16));
        $out = '';
        foreach (str_split($bytes) as $b) {
            $out .= self::ALPHABET[ord($b) % 32];
        }

        return $out;
    }

    public function qrPayload(Extracurricular $e): string
    {
        return 'MPE-'.$e->id.'-'.$this->qrCode($e);
    }

    public function rotateQr(Extracurricular $e): void
    {
        $e->forceFill(['qr_secret' => Str::random(40)])->save();
    }

    /** @return array{0:int,1:string}|null */
    public function parse(string $payload): ?array
    {
        return preg_match('/^MPE-(\d{1,10})-([A-Z0-9]{8})$/', strtoupper(trim($payload)), $m) ? [(int) $m[1], $m[2]] : null;
    }

    public function qrSvg(string $payload): string
    {
        $o = new \chillerlan\QRCode\QROptions(['outputType' => \chillerlan\QRCode\QRCode::OUTPUT_MARKUP_SVG, 'outputBase64' => false,
            'eccLevel' => \chillerlan\QRCode\QRCode::ECC_M, 'addQuietzone' => true, 'svgUseFillAttributes' => true]);

        return (new \chillerlan\QRCode\QRCode($o))->render($payload);
    }

    // ── Hak akses ────────────────────────────────────────────────────

    public function membership(Extracurricular $e, Student $s, ?string $year = null): ?ExtracurricularMember
    {
        return ExtracurricularMember::query()->active()->where('extracurricular_id', $e->id)->where('student_id', $s->id)
            ->where('academic_year', $year ?? $this->year())->first();
    }

    /** admin | teacher | recorder | member | null */
    public function access(User $u, Extracurricular $e): ?string
    {
        if ($u->role === Role::Admin) {
            return 'admin';
        }
        if ($u->role === Role::Teacher) {
            return $u->teacher && $e->teacher_id === $u->teacher->id ? 'teacher' : null;
        }
        if ($u->role === Role::Student && $u->student) {
            $m = $this->membership($e, $u->student);

            return $m ? ($m->can_record && $m->role ? 'recorder' : 'member') : null;
        }

        return null;
    }

    public function canManage(?string $access): bool
    {
        return in_array($access, ['admin', 'teacher'], true);
    }

    public function canRecord(?string $access): bool
    {
        return in_array($access, ['admin', 'teacher', 'recorder'], true);
    }

    // ── Periode ──────────────────────────────────────────────────────

    public function school(): School
    {
        return app(\App\Tenancy\TenantContext::class)->get();
    }

    public function year(): string
    {
        return $this->school()->currentAcademicYear();
    }

    public function semester(): string
    {
        return $this->school()->currentSemester();
    }

    public function now(): CarbonImmutable
    {
        return $this->school()->localNow();
    }

    // ── Pertemuan ────────────────────────────────────────────────────

    /** Buka (atau ambil) pertemuan pada tanggal tertentu. Nomor pertemuan = urutan dalam tahun ajaran. */
    public function open(Extracurricular $e, string $date, ?User $by = null): ExtracurricularSession
    {
        abort_unless($e->isActive(), 422, 'Ekskul ini nonaktif.');
        $year = $this->year();
        [$from, $to] = $this->school()->academicYearRange($year);
        if ($date < $from || $date > $to) {
            throw ValidationException::withMessages(['date' => 'Tanggal di luar tahun ajaran '.$year.'.']);
        }
        if ($date > $this->now()->toDateString()) {
            throw ValidationException::withMessages(['date' => 'Pertemuan tidak bisa dibuka untuk tanggal yang akan datang.']);
        }

        return DB::transaction(function () use ($e, $date, $by, $year) {
            $s = ExtracurricularSession::query()->where('extracurricular_id', $e->id)->whereDate('date', $date)->lockForUpdate()->first();
            if ($s) {
                return $s;
            }
            $s = ExtracurricularSession::create([
                'extracurricular_id' => $e->id, 'academic_year' => $year, 'semester' => $this->semester(), 'date' => $date, 'number' => 0,
                'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at, 'place' => $e->location, 'status' => ExtracurricularSession::OPEN, 'opened_by' => $by?->id,
            ]);
            $this->renumber($e, $year);

            return $s->refresh();
        });
    }

    /** Nomor "pertemuan ke-" mengikuti urutan tanggal dalam tahun ajaran (tetap benar walau ada yang dihapus/diisi mundur). */
    public function renumber(Extracurricular $e, string $year): void
    {
        $n = 0;
        foreach (ExtracurricularSession::query()->where('extracurricular_id', $e->id)->where('academic_year', $year)->orderBy('date')->orderBy('id')->get(['id', 'number']) as $s) {
            $n++;
            if ($s->number !== $n) {
                ExtracurricularSession::query()->whereKey($s->id)->update(['number' => $n]);
            }
        }
    }

    /** Sekarang dalam jam jadwal ekskul hari ini? (30 menit sebelum mulai s.d. jam selesai) */
    public function withinSchedule(Extracurricular $e, CarbonImmutable $now): bool
    {
        if (! $e->day || ! $e->starts_at || $now->dayOfWeekIso !== $e->day) {
            return false;
        }
        $hm = $now->format('H:i');
        $start = CarbonImmutable::parse($now->toDateString().' '.$e->starts_at, $now->timezone)->subMinutes(self::EARLY_MINUTES)->format('H:i');
        $end = $e->ends_at ?: CarbonImmutable::parse($now->toDateString().' '.$e->starts_at, $now->timezone)->addHours(2)->format('H:i');

        return $hm >= $start && $hm <= $end;
    }

    /** Tutup pertemuan: anggota yang belum tercatat otomatis Alpa. */
    public function close(ExtracurricularSession $s, User $by): void
    {
        abort_if($s->status === ExtracurricularSession::VALID, 422, 'Pertemuan sudah divalidasi.');
        DB::transaction(function () use ($s, $by) {
            $done = ExtracurricularAttendance::query()->where('extracurricular_session_id', $s->id)->pluck('student_id')->all();
            foreach ($this->memberStudents($s->extracurricular, $s->academic_year)->whereNotIn('id', $done) as $st) {
                ExtracurricularAttendance::create(['extracurricular_session_id' => $s->id, 'student_id' => $st->id, 'status' => 'A', 'method' => 'auto',
                    'recorded_by' => $by->id, 'recorded_name' => $by->name]);
            }
            $s->forceFill(['status' => ExtracurricularSession::DONE, 'closed_at' => now()])->save();
        });
    }

    /** @return Collection<int, Student> anggota (siswa aktif) pada tahun ajaran */
    public function memberStudents(Extracurricular $e, string $year): Collection
    {
        $ids = ExtracurricularMember::query()->active()->where('extracurricular_id', $e->id)->where('academic_year', $year)->pluck('student_id');

        return Student::query()->with('classroom:id,name')->whereIn('id', $ids)->orderBy('name')->get(['id', 'nis', 'name', 'classroom_id', 'is_active']);
    }

    // ── Scan QR oleh siswa ───────────────────────────────────────────

    public function scan(Student $student, string $payload, ?string $ip, ?UserDevice $device = null, ?CarbonImmutable $at = null): ExtracurricularAttendance
    {
        $school = $this->school();
        $now = ($at ?? CarbonImmutable::now())->setTimezone($school->timezone ?: config('tenancy.default_timezone'));

        $parsed = $this->parse($payload);
        if (! $parsed) {
            throw ValidationException::withMessages(['code' => 'Ini bukan QR ekskul. Scan QR ekskul yang dibawa pembina/pengurus.']);
        }
        $e = Extracurricular::find($parsed[0]); // di-scope sekolah aktif
        if (! $e || ! hash_equals($this->qrCode($e), $parsed[1])) {
            throw ValidationException::withMessages(['code' => 'QR ekskul ini sudah tidak berlaku. Minta pembina mencetak QR terbaru.']);
        }
        if (! $e->isActive()) {
            throw ValidationException::withMessages(['code' => 'Ekskul '.$e->name.' sedang nonaktif.']);
        }
        if (! $this->membership($e, $student)) {
            throw ValidationException::withMessages(['code' => 'Kamu belum terdaftar sebagai anggota '.$e->name.' tahun ajaran ini. Hubungi pembina.']);
        }
        if ($e->require_wifi && $this->network->isConfigured($school) && ! $this->network->allows($school, $ip)) {
            throw ValidationException::withMessages(['code' => 'Presensi '.$e->name.' wajib dari WiFi sekolah. Sambungkan HP ke WiFi sekolah lalu scan lagi.']);
        }

        $date = $now->toDateString();
        $session = ExtracurricularSession::query()->where('extracurricular_id', $e->id)->whereDate('date', $date)->first();
        $done = $session ? ExtracurricularAttendance::query()->where('extracurricular_session_id', $session->id)->where('student_id', $student->id)->where('status', 'H')->first() : null;
        if ($done) {
            return $done; // sudah hadir: scan ulang tidak mengubah apa pun
        }
        if ($session && $session->status !== ExtracurricularSession::OPEN) {
            throw ValidationException::withMessages(['code' => 'Pertemuan '.$e->name.' hari ini sudah ditutup. Hubungi pembina bila belum tercatat.']);
        }
        if (! $session) {
            if (! $this->withinSchedule($e, $now)) {
                throw ValidationException::withMessages(['code' => 'Belum ada pertemuan '.$e->name.' yang dibuka sekarang. Jadwal: '.$e->scheduleText().'.']);
            }
            $session = $this->open($e, $date);
        }

        return DB::transaction(function () use ($session, $student, $now, $ip, $device) {
            $a = ExtracurricularAttendance::query()->where('extracurricular_session_id', $session->id)->where('student_id', $student->id)->lockForUpdate()->first();
            if ($a && $a->status === 'H') {
                return $a;
            }
            $a ??= new ExtracurricularAttendance(['extracurricular_session_id' => $session->id, 'student_id' => $student->id]);
            $a->fill(['status' => 'H', 'method' => 'qr', 'checked_in_at' => $now, 'ip' => $ip, 'recorded_by' => $student->user_id, 'recorded_name' => $student->name]);
            $a->save();

            return $a;
        });
    }

    // ── Rekap ────────────────────────────────────────────────────────

    /**
     * Rekap per anggota: H/I/S/A, total pertemuan tercatat, persen hadir.
     *
     * @return list<array{student:array,role:?string,H:int,I:int,S:int,A:int,total:int,percent:?float}>
     */
    public function recap(Extracurricular $e, string $year, ?string $semester = null): array
    {
        $sessions = ExtracurricularSession::query()->where('extracurricular_id', $e->id)->where('academic_year', $year)
            ->when($semester, fn ($q) => $q->where('semester', $semester))->pluck('id');
        $counts = ExtracurricularAttendance::query()->whereIn('extracurricular_session_id', $sessions)
            ->selectRaw('student_id, status, count(*) as n')->groupBy('student_id', 'status')->get()->groupBy('student_id');
        $members = ExtracurricularMember::query()->active()->where('extracurricular_id', $e->id)->where('academic_year', $year)->get()->keyBy('student_id');

        return $this->memberStudents($e, $year)->map(function (Student $s) use ($counts, $members) {
            $c = ($counts->get($s->id) ?? collect())->pluck('n', 'status');
            $row = ['student' => ['id' => $s->id, 'nis' => $s->nis, 'name' => $s->name, 'classroom' => $s->classroom?->name], 'role' => $members->get($s->id)?->role];
            foreach (['H', 'I', 'S', 'A'] as $k) {
                $row[$k] = (int) ($c[$k] ?? 0);
            }
            $row['total'] = $row['H'] + $row['I'] + $row['S'] + $row['A'];
            $row['percent'] = $row['total'] ? round($row['H'] / $row['total'] * 100, 1) : null;

            return $row;
        })->values()->all();
    }

    // ── Nilai rapor ──────────────────────────────────────────────────

    /**
     * Predikat yang SUDAH dikirim koordinator, untuk Leger rapor (draf tidak ikut).
     *
     * @return array<int, list<array{ekskul:Extracurricular, grade:string}>> per siswa
     */
    public function sentGrades(Collection $studentIds, string $year, string $semester): array
    {
        $out = [];
        $rows = ExtracurricularMember::query()->active()->with('extracurricular:id,name,leger_name')->whereIn('student_id', $studentIds)->where('academic_year', $year)->orderBy('id')->get();
        foreach ($rows as $m) {
            $g = $m->sentGrade($semester);
            if ($g && $m->extracurricular) {
                $out[$m->student_id][] = ['ekskul' => $m->extracurricular, 'grade' => $g];
            }
        }

        return $out;
    }

    /** Alasan kiriman nilai terkunci, atau null: periode dikunci admin, atau tenggat cetak rapor semester ini sudah lewat. */
    public function legerLock(): ?string
    {
        $school = $this->school();
        if ($school->termLocked($school->currentTerm())) {
            return 'Nilai '.$school->currentTerm().' sudah dikunci admin.';
        }
        $deadline = (string) $school->setting('leger.deadline_print', '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) {
            return null;
        }
        // Tenggat semester lalu yang belum diganti tidak mengunci semester berjalan.
        [$start] = $school->academicYearRange($this->year());
        if ($this->semester() === 'Genap') {
            $start = $school->semesterCalendar()['genap_start'] ?? CarbonImmutable::parse($start)->addMonths(6)->toDateString();
        }

        return $deadline >= $start && $this->now()->toDateString() > $deadline
            ? 'Kiriman dikunci karena tenggat cetak rapor ('.CarbonImmutable::parse($deadline)->translatedFormat('j F Y').') sudah lewat. Minta admin mengubah tenggat di menu Leger Rapor bila nilai harus diperbaiki.'
            : null;
    }

    /** Nama kolom master leger untuk ekskul ini, per tingkat: ['X' => 'BOLA VOLLY', 'XI' => null]. */
    public function legerColumns(Extracurricular $e, iterable $grades): array
    {
        $leger = app(LegerService::class);
        $out = [];
        foreach ($grades as $g) {
            $cols = $leger->structureForGrade($this->school(), $g === '' ? null : (string) $g)['extracurriculars'];
            $j = $leger->extraColumn($cols, $e);
            $out[(string) $g] = $j === null ? null : $cols[$j];
        }

        return $out;
    }

    /**
     * Kirim predikat semester berjalan ke rapor. Langsung berlaku, tanpa persetujuan wali kelas.
     *
     * @return array{sent:int, unmatched:int}
     */
    public function sendGrades(Extracurricular $e, User $by): array
    {
        $school = $this->school();
        abort_unless(\App\Support\Plan::allows($school->plan, 'leger'), 403, 'Leger Rapor tidak termasuk paket sekolah.');
        if ($lock = $this->legerLock()) {
            abort(422, $lock);
        }
        $leger = app(LegerService::class);
        $sem = $this->semester();
        $term = $school->currentTerm();
        $res = DB::transaction(function () use ($e, $leger, $school, $sem, $term) {
            $members = ExtracurricularMember::query()->active()->where('extracurricular_id', $e->id)->where('academic_year', $this->year())->lockForUpdate()->get();
            $students = Student::query()->with('classroom')->whereIn('id', $members->pluck('student_id'))->where('is_active', true)->get()->keyBy('id');
            $sent = $unmatched = 0;
            $classes = [];
            foreach ($members as $m) {
                $new = ($m->grades[$sem] ?? null) ?: null;
                $c = $students->get($m->student_id)?->classroom;
                if ($new === $m->sentGrade($sem) || ! $c) {
                    continue;
                }
                $j = $leger->extraColumn($leger->structure($school, $c)['extracurriculars'], $e);
                if ($new && $j === null) {
                    $unmatched++;

                    continue;
                }
                $all = $m->grades_sent ?? [];
                unset($all[$sem]);
                if ($new) {
                    $all[$sem] = ['g' => $new, 'at' => now()->toIso8601String()];
                }
                $m->forceFill(['grades_sent' => $all ?: null])->save();
                // Isian lama di leger tidak boleh muncul lagi saat koordinator mengosongkan nilai.
                $entry = $j === null ? null : \App\Models\LegerEntry::query()->where('student_id', $m->student_id)->where('term', $term)->first();
                if ($entry && ($entry->extras[$j] ?? '') !== '') {
                    $x = $entry->extras;
                    $x[$j] = '';
                    $entry->forceFill(['extras' => $x])->save();
                }
                $sent++;
                $classes[$c->id] = $c;
            }

            return compact('sent', 'unmatched', 'classes');
        });
        if (! $res['sent']) {
            abort(422, $res['unmatched'] ? $res['unmatched'].' nilai belum bisa dikirim: '.$e->name.' tidak ada di master leger tingkat siswa. Pilih "Nama di rapor" dulu.' : 'Tidak ada perubahan nilai untuk dikirim.');
        }
        app(\App\Services\Platform\AuditLogger::class)->log('ekskul.grades_sent', "Nilai ekskul {$e->name} dikirim ke rapor {$term}: {$res['sent']} siswa", $school, $by);
        foreach ($res['classes'] as $c) {
            $u = $c->loadMissing('homeroomTeacher.user')->homeroomTeacher?->user;
            if ($u && $u->id !== $by->id) {
                rescue(fn () => app(\App\Services\Notify\Notifier::class)->send([$u], 'leger', 'Nilai ekskul '.$e->name.' masuk rapor', 'Kelas '.$c->name.' · dikirim oleh '.$by->name.'.', '#/leger?kelas='.$c->id));
            }
        }

        return ['sent' => $res['sent'], 'unmatched' => $res['unmatched']];
    }

    /** Status kiriman nilai ekskul yang punya anggota di satu kelas (kartu wali kelas di Leger). */
    public function legerStatus(\App\Models\Classroom $c): array
    {
        $sem = $this->semester();
        $ids = Student::query()->where('classroom_id', $c->id)->where('is_active', true)->pluck('id');
        $by = ExtracurricularMember::query()->active()->whereIn('student_id', $ids)->where('academic_year', $this->year())->get()->groupBy('extracurricular_id');

        return Extracurricular::query()->with('teacher:id,name')->whereIn('id', $by->keys())->where('status', 'aktif')->orderBy('name')->get()->map(function (Extracurricular $e) use ($by, $c, $sem) {
            $ms = $by[$e->id];
            $sent = $ms->filter(fn ($m) => $m->sentGrade($sem));

            return [
                'id' => $e->id, 'name' => $e->name, 'column' => $this->legerColumns($e, [(string) $c->grade])[(string) $c->grade], 'teacher' => $e->teacher?->name,
                'members' => $ms->count(), 'sent' => $sent->count(),
                'sent_at' => $sent->map(fn ($m) => $m->grades_sent[$sem]['at'] ?? null)->filter()->max(),
            ];
        })->values()->all();
    }
}
