<?php

namespace App\Services\Grades;

use App\Enums\Role;
use App\Models\Classroom;
use App\Models\GradeBook;
use App\Models\GradeEntry;
use App\Models\LegerEntry;
use App\Models\LegerSubmission;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\LegerService;
use App\Services\Notify\Notifier;
use App\Services\Platform\AuditLogger;
use App\Support\Plan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Integrasi Daftar Nilai → Leger Rapor (Skema B, keputusan pemilik 16 Des 2026).
 *
 *  - Pemetaan mapel per tingkat: nama mapel Jadwal KBM / Daftar Nilai → kolom mapel master rapor tingkat itu.
 *    Otomatis bila namanya sama setelah dinormalkan (B. → Bahasa, PJOK, PKK, PAI, "dan Budi Pekerti" diabaikan,
 *    semua mapel "agama" → satu kolom agama); sisanya dipilih admin (settings.leger.integration.mapping[tingkat][mapel]).
 *  - Nilai yang dikirim = Nilai Rapor Daftar Nilai (SummativeMath, rerata S/STS/SAS dibulatkan).
 *  - Alur: Draf → guru "Kirim ke Leger" (syarat: semua siswa punya Nilai Rapor; kolom gabungan boleh sebagian)
 *    → wali kelas Terima / Kembalikan (+catatan). Guru yang juga wali kelas itu → otomatis diterima.
 *    Guru boleh tarik kembali selama belum diterima. Setelah diterima: guru "Minta revisi" → wali setujui (kolom dikosongkan
 *    sampai guru kirim ulang) atau tolak. Admin dapat bertindak sebagai penerima (kelas tanpa wali).
 *  - Satu kolom dari beberapa buku (Agama, Konsentrasi Keahlian): gabung per siswa; dua nilai → rerata.
 *  - Kolom yang tertaut terkunci untuk diketik wali; nilai belum dikirim tampil sebagai pratinjau (tidak dihitung ranking).
 *  - Tenggat kirim & cetak (settings.leger.deadline_send / deadline_print, Y-m-d) + pengingat H-2 dari lifecycle:daily.
 */
class LegerIntegration
{
    /** Penanda "jangan dikirim ke leger" di pemetaan manual. */
    public const EXCLUDED = '-';

    private const ALIAS = [
        'pjok' => 'pendidikan jasmani olahraga dan kesehatan', 'penjaskes' => 'pendidikan jasmani olahraga dan kesehatan',
        'pjo' => 'pendidikan jasmani olahraga dan kesehatan', 'pkk' => 'projek kreatif dan kewirausahaan',
        'mtk' => 'matematika', 'mm' => 'matematika', 'ppkn' => 'pendidikan pancasila', 'pkn' => 'pendidikan pancasila',
        'pp' => 'pendidikan pancasila', 'bindo' => 'bahasa indonesia', 'bing' => 'bahasa inggris', 'bjawa' => 'bahasa jawa',
        'pai' => 'pendidikan agama islam', 'pak' => 'pendidikan agama kristen',
    ];

    public function __construct(private LegerService $leger, private Notifier $notifier, private AuditLogger $audit) {}

    public function enabled(School $school): bool
    {
        return Plan::allows($school->plan, 'leger');
    }

    // ── Pemetaan ─────────────────────────────────────────────────────

    /** "B. Jawa" → "bahasa jawa"; "Pendidikan Agama dan Budi Pekerti" → "pendidikan agama". */
    public function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = str_replace(['&', 'olah raga'], [' dan ', 'olahraga'], $s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        $words = array_map(fn ($w) => match ($w) { 'b', 'bhs', 'bah' => 'bahasa', 'pend', 'pdd' => 'pendidikan', default => $w }, preg_split('/\s+/', trim($s)) ?: []);
        $s = implode(' ', $words);
        $s = self::ALIAS[str_replace(' ', '', $s)] ?? $s;
        $s = preg_replace('/\s+dan budi pekerti$/', '', $s);

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    private function key(string $subject): string
    {
        return mb_strtolower(trim($subject));
    }

    /** Pemetaan manual admin untuk satu tingkat: [mapel huruf kecil => nama kolom | "-"]. */
    public function manual(School $school, ?string $grade): array
    {
        return (array) $school->setting('leger.integration.mapping.'.($grade ?? '_'), []);
    }

    /**
     * Kolom leger (indeks master) untuk satu nama mapel, plus cara mendapatkannya.
     *
     * @param  list<array{name:string}>  $columns
     * @return array{0:?int,1:string} [indeks|null, manual|otomatis|dikecualikan|belum]
     */
    public function resolve(array $columns, array $manual, string $subject): array
    {
        $m = $manual[$this->key($subject)] ?? null;
        if ($m === self::EXCLUDED) {
            return [null, 'dikecualikan'];
        }
        if (is_string($m) && $m !== '') {
            foreach ($columns as $j => $c) {
                if ($this->norm($c['name']) === $this->norm($m)) {
                    return [$j, 'manual'];
                }
            }
        }
        $n = $this->norm($subject);
        foreach ($columns as $j => $c) {
            if ($this->norm($c['name']) === $n) {
                return [$j, 'otomatis'];
            }
        }
        if (str_contains($n, 'agama')) {
            $hits = array_keys(array_filter($columns, fn ($c) => str_contains($this->norm($c['name']), 'agama')));
            if (count($hits) === 1) {
                return [$hits[0], 'otomatis'];
            }
        }

        return [null, 'belum'];
    }

    public function columnFor(School $school, Classroom $c, string $subject): ?int
    {
        return $this->resolve($this->leger->structure($school, $c)['subjects'], $this->manual($school, $c->grade), $subject)[0];
    }

    /** Mapel yang diajarkan di kelas-kelas satu tingkat (Jadwal KBM + buku nilai semester berjalan). */
    public function subjectsForGrade(School $school, ?string $grade): Collection
    {
        $ids = Classroom::query()->where('grade', $grade)->pluck('id');
        $term = $this->leger->term($school);

        return Schedule::query()->whereIn('classroom_id', $ids)->pluck('subject')
            ->merge(GradeBook::query()->whereIn('classroom_id', $ids)->where('term', $term)->pluck('subject'))
            ->map(fn ($s) => trim((string) $s))->filter()->unique(fn ($s) => $this->key($s))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /** Tabel pemetaan untuk admin. */
    public function mappingView(School $school, string $grade): array
    {
        $st = $this->leger->structureForGrade($school, $grade);
        $manual = $this->manual($school, $grade);
        $subjects = $this->subjectsForGrade($school, $grade)->map(function ($s) use ($st, $manual) {
            [$j, $how] = $this->resolve($st['subjects'], $manual, $s);

            return ['subject' => $s, 'column' => $j, 'column_name' => $j === null ? null : $st['subjects'][$j]['name'], 'how' => $how];
        })->values();
        $used = $subjects->pluck('column')->filter(fn ($j) => $j !== null)->unique()->all();

        return [
            'grade' => $grade, 'columns' => array_map(fn ($c, $j) => ['index' => $j, 'name' => $c['name'], 'linked' => in_array($j, $used, true)], $st['subjects'], array_keys($st['subjects'])),
            'subjects' => $subjects->all(),
            'summary' => ['otomatis' => $subjects->where('how', 'otomatis')->count(), 'manual' => $subjects->where('how', 'manual')->count(),
                'belum' => $subjects->where('how', 'belum')->count(), 'dikecualikan' => $subjects->where('how', 'dikecualikan')->count()],
        ];
    }

    /** @param array<string, ?string> $map mapel → nama kolom | "-" | null (ikut otomatis) */
    public function saveMapping(School $school, string $grade, array $map): void
    {
        if (! in_array($grade, $school->grades(), true)) {
            throw ValidationException::withMessages(['grade' => 'Tingkat '.$grade.' tidak dikenal.']);
        }
        $cols = array_map(fn ($c) => $this->norm($c['name']), $this->leger->structureForGrade($school, $grade)['subjects']);
        $out = [];
        foreach ($map as $subject => $col) {
            $subject = trim((string) $subject);
            $col = trim((string) $col);
            if ($subject === '' || $col === '') {
                continue;
            }
            if ($col !== self::EXCLUDED && ! in_array($this->norm($col), $cols, true)) {
                throw ValidationException::withMessages(['map' => 'Kolom "'.$col.'" tidak ada di master tingkat '.$grade.'.']);
            }
            $out[$this->key($subject)] = mb_substr($col, 0, 160);
        }
        $settings = $school->settings ?? [];
        data_set($settings, 'leger.integration.mapping.'.$grade, $out);
        $school->forceFill(['settings' => $settings])->save();
    }

    // ── Nilai & status ───────────────────────────────────────────────

    /** Nilai Rapor per siswa aktif kelas dari satu buku: [student_id => int|null]. */
    public function raporValues(GradeBook $book): array
    {
        $entries = GradeEntry::query()->where('grade_book_id', $book->id)->get()->keyBy('student_id');

        return Student::query()->where('classroom_id', $book->classroom_id)->where('is_active', true)->orderBy('name')->pluck('id')
            ->mapWithKeys(function ($sid) use ($entries, $book) {
                $e = $entries->get($sid);

                return [$sid => $e ? SummativeMath::compute(['lm' => (array) ($e->lm ?? []), 'sts_nontes' => $e->sts_nontes, 'sts_tes' => $e->sts_tes,
                    'sas_nontes' => $e->sas_nontes, 'sas_tes' => $e->sas_tes], $book->lm_count)['rapor'] : null];
            })->all();
    }

    /**
     * Sumber nilai tiap kolom leger di satu kelas: buku nilai (semester berjalan) + mapel Jadwal KBM yang belum punya buku.
     *
     * @return array<int, list<array{book:?GradeBook, subject:string, teacher_id:?int, teacher:?string}>>
     */
    public function sources(School $school, Classroom $c): array
    {
        $st = $this->leger->structure($school, $c);
        $manual = $this->manual($school, $c->grade);
        $term = $this->leger->term($school);
        $books = GradeBook::query()->with('teacher:id,name,user_id')->where('classroom_id', $c->id)->where('term', $term)->get();
        $out = [];
        $seen = [];
        foreach ($books as $b) {
            [$j] = $this->resolve($st['subjects'], $manual, $b->subject);
            if ($j !== null) {
                $out[$j][] = ['book' => $b, 'subject' => $b->subject, 'teacher_id' => $b->teacher_id, 'teacher' => $b->teacher?->name];
                $seen[$this->key($b->subject).'|'.$b->teacher_id] = true;
            }
        }
        Schedule::query()->with('teacher:id,name')->where('classroom_id', $c->id)->get(['subject', 'teacher_id'])
            ->unique(fn ($s) => $this->key((string) $s->subject).'|'.$s->teacher_id)
            ->each(function ($s) use (&$out, &$seen, $st, $manual) {
                $k = $this->key((string) $s->subject).'|'.$s->teacher_id;
                if (trim((string) $s->subject) === '' || isset($seen[$k])) {
                    return;
                }
                [$j] = $this->resolve($st['subjects'], $manual, (string) $s->subject);
                if ($j !== null) {
                    $out[$j][] = ['book' => null, 'subject' => trim((string) $s->subject), 'teacher_id' => $s->teacher_id, 'teacher' => $s->teacher?->name];
                    $seen[$k] = true;
                }
            });
        ksort($out);

        return $out;
    }

    /** Indeks kolom yang terhubung dengan Daftar Nilai (dikunci dari ketikan wali). */
    public function linkedColumns(School $school, Classroom $c): array
    {
        if (! $this->enabled($school)) {
            return [];
        }
        $cols = array_keys($this->sources($school, $c));
        $st = $this->leger->structure($school, $c);
        // Kolom yang sudah punya kiriman (mis. jadwal berubah) tetap terkunci.
        $sent = LegerSubmission::query()->where('classroom_id', $c->id)->where('term', $this->leger->term($school))->pluck('subject_column')
            ->map(fn ($n) => $this->indexOf($st, $n))->filter(fn ($j) => $j !== null)->all();

        return array_values(array_unique(array_merge($cols, $sent)));
    }

    private function indexOf(array $st, string $name): ?int
    {
        foreach ($st['subjects'] as $j => $s) {
            if ($this->norm($s['name']) === $this->norm($name)) {
                return $j;
            }
        }

        return null;
    }

    /** Gabung per siswa: satu nilai → nilai itu; beberapa → rerata dibulatkan. */
    private function combine(array $lists): array
    {
        $out = [];
        foreach ($lists as $sid => $vals) {
            $vals = array_values(array_filter($vals, fn ($v) => $v !== null && $v !== ''));
            $out[$sid] = $vals ? (count($vals) === 1 ? (float) $vals[0] : (float) round(array_sum($vals) / count($vals), 0, PHP_ROUND_HALF_UP)) : null;
        }

        return $out;
    }

    /** Tulis ulang satu kolom leger kelas dari kiriman yang diterima (semester berjalan). */
    public function applyColumn(School $school, Classroom $c, string $column): void
    {
        $term = $this->leger->term($school);
        $st = $this->leger->structure($school, $c);
        $j = $this->indexOf($st, $column);
        if ($j === null) {
            return;
        }
        $subs = LegerSubmission::query()->where('classroom_id', $c->id)->where('term', $term)->whereIn('status', LegerSubmission::IN_LEGER)->get()
            ->filter(fn ($s) => $this->norm($s->subject_column) === $this->norm($column));
        $lists = [];
        foreach ($subs as $s) {
            foreach ((array) $s->scores as $sid => $v) {
                $lists[(int) $sid][] = $v;
            }
        }
        $vals = $this->combine($lists);
        $n = count($st['subjects']);
        $students = Student::query()->where('classroom_id', $c->id)->where('is_active', true)->pluck('id');
        $entries = LegerEntry::query()->where('classroom_id', $c->id)->where('term', $term)->get()->keyBy('student_id');
        foreach ($students as $sid) {
            $e = $entries->get($sid);
            $v = $vals[$sid] ?? null;
            $old = $e ? array_pad(array_slice((array) $e->scores, 0, $n), $n, null) : array_fill(0, $n, null);
            if (($old[$j] ?? null) === $v || (! $e && $v === null)) {
                continue;
            }
            $old[$j] = $v;
            $e ??= new LegerEntry(['student_id' => $sid, 'term' => $term, 'classroom_id' => $c->id]);
            $e->classroom_id = $c->id;
            $e->scores = $old;
            $e->save();
        }
    }

    private function status(?LegerSubmission $s): string
    {
        return $s?->status ?? 'draft';
    }

    /** Ringkasan untuk kartu "Leger Rapor" di Daftar Nilai guru. */
    public function bookInfo(School $school, GradeBook $book): ?array
    {
        if (! $this->enabled($school)) {
            return null;
        }
        $c = Classroom::query()->with('homeroomTeacher:id,name')->findOrFail($book->classroom_id);
        $current = $book->term === $this->leger->term($school);
        $st = $this->leger->structure($school, $c);
        [$j, $how] = $this->resolve($st['subjects'], $this->manual($school, $c->grade), $book->subject);
        $sub = LegerSubmission::query()->where('grade_book_id', $book->id)->first();
        $vals = $this->raporValues($book);
        $missing = count(array_filter($vals, fn ($v) => $v === null));
        $shared = $j !== null && count($this->sources($school, $c)[$j] ?? []) > 1;
        $status = $this->status($sub);

        return [
            'column' => $j === null ? null : $st['subjects'][$j]['name'], 'mapping' => $how, 'current_term' => $current,
            'homeroom' => $c->homeroomTeacher?->name, 'self_homeroom' => $c->homeroom_teacher_id === $book->teacher_id,
            'status' => $status, 'note' => $sub?->note, 'reason' => $sub?->revision_reason,
            'sent_at' => $sub?->sent_at?->toIso8601String(), 'reviewed_at' => $sub?->reviewed_at?->toIso8601String(),
            'students' => count($vals), 'missing' => $missing, 'shared' => $shared,
            'can_send' => $current && $j !== null && in_array($status, ['draft', LegerSubmission::RETURNED], true) && ($shared ? $missing < count($vals) : $missing === 0) && count($vals) > 0,
            'deadline' => $school->setting('leger.deadline_send') ?: null,
        ];
    }

    // ── Aksi guru ────────────────────────────────────────────────────

    public function send(School $school, GradeBook $book, User $by): LegerSubmission
    {
        abort_unless($this->enabled($school), 403, 'Leger Rapor tidak termasuk paket sekolah.');
        abort_if($school->termLocked($book->term), 422, "Nilai {$book->term} sudah dikunci admin.");
        abort_unless($book->term === $this->leger->term($school), 422, 'Hanya Daftar Nilai semester berjalan ('.$this->leger->term($school).') yang bisa dikirim ke leger.');
        $c = Classroom::query()->findOrFail($book->classroom_id);
        $book->setRelation('classroom', $c);
        $st = $this->leger->structure($school, $c);
        [$j] = $this->resolve($st['subjects'], $this->manual($school, $c->grade), $book->subject);
        abort_if($j === null, 422, 'Mapel "'.$book->subject.'" belum dipetakan ke kolom leger tingkat '.($c->grade ?: '-').'. Minta admin melengkapi Pemetaan mapel di menu Leger Rapor.');
        $sub = LegerSubmission::query()->where('grade_book_id', $book->id)->first();
        abort_if($sub && ! in_array($sub->status, [LegerSubmission::RETURNED], true), 422, match ($sub?->status) {
            LegerSubmission::SENT => 'Nilai sudah dikirim dan menunggu wali kelas.', LegerSubmission::REVISION => 'Permintaan revisi masih menunggu wali kelas.',
            default => 'Nilai sudah diterima wali kelas. Gunakan "Minta revisi" untuk mengubah.',
        });
        $vals = $this->raporValues($book);
        abort_if(! $vals, 422, 'Kelas ini belum punya siswa aktif.');
        $empty = array_keys(array_filter($vals, fn ($v) => $v === null));
        $shared = count($this->sources($school, $c)[$j] ?? []) > 1;
        if ($shared ? count($empty) === count($vals) : $empty) {
            $names = Student::query()->whereIn('id', array_slice($empty, 0, 3))->orderBy('name')->pluck('name')->implode(', ');
            abort(422, count($empty).' siswa belum punya Nilai Rapor ('.$names.(count($empty) > 3 ? ', …' : '').'). Lengkapi minimal satu kolom (LM, STS, atau SAS) lalu kirim lagi.');
        }
        $sub ??= new LegerSubmission(['grade_book_id' => $book->id]);
        $sub->fill(['classroom_id' => $c->id, 'term' => $book->term, 'subject_column' => $st['subjects'][$j]['name'], 'status' => LegerSubmission::SENT,
            'scores' => array_filter($vals, fn ($v) => $v !== null), 'note' => null, 'revision_reason' => null, 'sent_at' => now(), 'sent_by' => $by->id,
            'reviewed_at' => null, 'reviewed_by' => null])->save();

        if ($c->homeroom_teacher_id && $c->homeroom_teacher_id === $book->teacher_id) {
            // Guru yang juga wali kelas itu: langsung diterima.
            $sub->forceFill(['status' => LegerSubmission::ACCEPTED, 'reviewed_at' => now(), 'reviewed_by' => $by->id])->save();
            $this->applyColumn($school, $c, $sub->subject_column);
        } else {
            $this->notifyReceivers($c, 'Nilai '.$book->subject.' dikirim ke leger', 'Kelas '.$c->name.' · dari '.($book->teacher?->name ?? 'guru').'. Periksa lalu terima atau kembalikan.');
        }

        return $sub;
    }

    public function withdraw(GradeBook $book): void
    {
        $sub = LegerSubmission::query()->where('grade_book_id', $book->id)->first();
        abort_unless($sub && $sub->status === LegerSubmission::SENT, 422, 'Hanya kiriman yang belum diterima wali kelas yang bisa ditarik kembali.');
        $sub->delete();
    }

    public function requestRevision(School $school, GradeBook $book, User $by, string $reason): LegerSubmission
    {
        $sub = LegerSubmission::query()->where('grade_book_id', $book->id)->first();
        abort_unless($sub && $sub->status === LegerSubmission::ACCEPTED, 422, 'Revisi hanya untuk nilai yang sudah diterima wali kelas.');
        abort_if($school->termLocked($book->term), 422, "Nilai {$book->term} sudah dikunci admin.");
        $book->setRelation('classroom', Classroom::query()->findOrFail($book->classroom_id));
        $sub->forceFill(['status' => LegerSubmission::REVISION, 'revision_reason' => mb_substr(trim($reason), 0, 500), 'note' => null])->save();
        $this->audit->log('leger.revision_requested', "Minta revisi nilai {$book->subject} {$book->classroom->name}: ".$sub->revision_reason, $school, $by);
        if ($book->classroom->homeroom_teacher_id === $book->teacher_id) {
            return $this->approveRevision($school, $sub, $by);
        }
        $this->notifyReceivers($book->classroom, 'Permintaan revisi nilai '.$book->subject, 'Kelas '.$book->classroom->name.': '.$sub->revision_reason);

        return $sub;
    }

    // ── Aksi wali kelas / admin ──────────────────────────────────────

    public function canReview(User $u, Classroom $c): bool
    {
        return $u->role === Role::Admin || ($u->teacher && $c->homeroom_teacher_id === $u->teacher->id);
    }

    public function accept(School $school, LegerSubmission $sub, User $by): void
    {
        abort_unless($sub->status === LegerSubmission::SENT, 422, 'Kiriman ini tidak sedang menunggu.');
        abort_if($school->termLocked($sub->term), 422, "Nilai {$sub->term} sudah dikunci admin.");
        $sub->forceFill(['status' => LegerSubmission::ACCEPTED, 'reviewed_at' => now(), 'reviewed_by' => $by->id, 'note' => null])->save();
        $sub->loadMissing('book.teacher.user', 'classroom');
        $this->applyColumn($school, $sub->classroom, $sub->subject_column);
        $this->notifyTeacher($sub, 'Nilai '.$sub->book?->subject.' diterima wali kelas', 'Kelas '.$sub->classroom->name.' · nilai sudah masuk Leger Rapor.');
    }

    /** @return int jumlah kiriman yang diterima */
    public function acceptAll(School $school, Classroom $c, User $by): int
    {
        $subs = LegerSubmission::query()->where('classroom_id', $c->id)->where('term', $this->leger->term($school))->where('status', LegerSubmission::SENT)->get();
        $subs->each(fn ($s) => $this->accept($school, $s, $by));

        return $subs->count();
    }

    public function returnBack(School $school, LegerSubmission $sub, User $by, string $note): void
    {
        abort_unless($sub->status === LegerSubmission::SENT, 422, 'Kiriman ini tidak sedang menunggu.');
        $sub->forceFill(['status' => LegerSubmission::RETURNED, 'reviewed_at' => now(), 'reviewed_by' => $by->id, 'note' => mb_substr(trim($note), 0, 500)])->save();
        $sub->loadMissing('book.teacher.user', 'classroom');
        $this->notifyTeacher($sub, 'Nilai '.$sub->book?->subject.' dikembalikan wali kelas', 'Kelas '.$sub->classroom->name.': '.$sub->note);
    }

    public function approveRevision(School $school, LegerSubmission $sub, User $by): LegerSubmission
    {
        abort_unless($sub->status === LegerSubmission::REVISION, 422, 'Tidak ada permintaan revisi.');
        abort_if($school->termLocked($sub->term), 422, "Nilai {$sub->term} sudah dikunci admin.");
        $sub->forceFill(['status' => LegerSubmission::RETURNED, 'reviewed_at' => now(), 'reviewed_by' => $by->id, 'note' => 'Revisi disetujui. Perbaiki nilai lalu kirim ulang.'])->save();
        $sub->loadMissing('book.teacher.user', 'classroom');
        $this->applyColumn($school, $sub->classroom, $sub->subject_column);
        $this->audit->log('leger.revision_approved', "Revisi nilai {$sub->book?->subject} {$sub->classroom->name} disetujui", $school, $by);
        if ($sub->book?->teacher_id !== $sub->classroom->homeroom_teacher_id) {
            $this->notifyTeacher($sub, 'Revisi nilai '.$sub->book?->subject.' disetujui', 'Kelas '.$sub->classroom->name.'. Perbaiki Daftar Nilai lalu kirim ulang ke leger.');
        }

        return $sub;
    }

    public function rejectRevision(School $school, LegerSubmission $sub, User $by, string $note): void
    {
        abort_unless($sub->status === LegerSubmission::REVISION, 422, 'Tidak ada permintaan revisi.');
        $sub->forceFill(['status' => LegerSubmission::ACCEPTED, 'reviewed_at' => now(), 'reviewed_by' => $by->id, 'note' => mb_substr(trim($note), 0, 500) ?: 'Revisi ditolak.'])->save();
        $sub->loadMissing('book.teacher.user', 'classroom');
        $this->audit->log('leger.revision_rejected', "Revisi nilai {$sub->book?->subject} {$sub->classroom->name} ditolak: {$sub->note}", $school, $by);
        $this->notifyTeacher($sub, 'Revisi nilai '.$sub->book?->subject.' ditolak', 'Kelas '.$sub->classroom->name.': '.$sub->note);
    }

    // ── Tampilan leger & pantau ──────────────────────────────────────

    /** Status per kolom + pratinjau nilai belum dikirim, untuk lembar leger wali kelas. */
    public function sheetInfo(School $school, Classroom $c): ?array
    {
        if (! $this->enabled($school)) {
            return null;
        }
        $st = $this->leger->structure($school, $c);
        $term = $this->leger->term($school);
        $subs = LegerSubmission::query()->where('classroom_id', $c->id)->where('term', $term)->get()->keyBy('grade_book_id');
        $sources = $this->sources($school, $c);
        // Kiriman yang kolomnya tidak lagi bersumber (mis. jadwal berubah) tetap ditampilkan.
        foreach ($subs as $s) {
            $j = $this->indexOf($st, $s->subject_column);
            if ($j !== null && ! collect($sources[$j] ?? [])->contains(fn ($x) => $x['book']?->id === $s->grade_book_id)) {
                $b = GradeBook::query()->with('teacher:id,name')->find($s->grade_book_id);
                $sources[$j][] = ['book' => $b, 'subject' => $b?->subject ?? '-', 'teacher_id' => $b?->teacher_id, 'teacher' => $b?->teacher?->name];
            }
        }
        ksort($sources);
        $columns = [];
        $preview = [];
        foreach ($sources as $j => $items) {
            $list = [];
            $live = [];
            $inLeger = false;
            foreach ($items as $it) {
                $s = $it['book'] ? $subs->get($it['book']->id) : null;
                $status = $it['book'] ? $this->status($s) : 'none';
                $inLeger = $inLeger || in_array($status, LegerSubmission::IN_LEGER, true);
                $list[] = ['submission_id' => $s?->id, 'book_id' => $it['book']?->id, 'subject' => $it['subject'], 'teacher' => $it['teacher'], 'teacher_id' => $it['teacher_id'], 'status' => $status,
                    'sent_at' => $s?->sent_at?->toIso8601String(), 'note' => $s?->note, 'reason' => $s?->revision_reason];
                if ($it['book'] && ! in_array($status, LegerSubmission::IN_LEGER, true)) {
                    foreach ($this->raporValues($it['book']) as $sid => $v) {
                        $live[$sid][] = $v;
                    }
                }
            }
            $columns[] = ['index' => $j, 'name' => $st['subjects'][$j]['name'], 'state' => $this->aggregate(array_column($list, 'status')), 'items' => $list];
            if (! $inLeger) {
                foreach ($this->combine($live) as $sid => $v) {
                    if ($v !== null) {
                        $preview[$sid][$j] = $v;
                    }
                }
            }
        }
        $states = array_column($columns, 'state');

        return [
            'columns' => $columns, 'preview' => (object) $preview,
            'summary' => ['linked' => count($columns), 'accepted' => count(array_filter($states, fn ($x) => $x === 'accepted')), 'sent' => count(array_filter($columns, fn ($x) => collect($x['items'])->contains('status', LegerSubmission::SENT)))],
            'deadline_send' => $school->setting('leger.deadline_send') ?: null, 'deadline_print' => $school->setting('leger.deadline_print') ?: null,
        ];
    }

    /** Status gabungan satu kolom: accepted · revision · sent · returned · partial · draft. */
    private function aggregate(array $statuses): string
    {
        $s = collect($statuses);
        if ($s->isEmpty()) {
            return 'draft';
        }
        if ($s->every(fn ($x) => $x === LegerSubmission::ACCEPTED)) {
            return 'accepted';
        }
        foreach ([LegerSubmission::REVISION, LegerSubmission::RETURNED] as $k) {
            if ($s->contains($k)) {
                return $k;
            }
        }
        if ($s->every(fn ($x) => in_array($x, [LegerSubmission::ACCEPTED, LegerSubmission::SENT], true))) {
            return 'sent';
        }

        return $s->contains(fn ($x) => in_array($x, [LegerSubmission::ACCEPTED, LegerSubmission::SENT], true)) ? 'partial' : 'draft';
    }

    /** Matriks kelas × kolom satu tingkat untuk admin. */
    public function monitor(School $school, string $grade): array
    {
        $st = $this->leger->structureForGrade($school, $grade);
        $classes = Classroom::query()->with('homeroomTeacher:id,name')->where('grade', $grade)->orderBy('name')->get()->sortBy('name', SORT_NATURAL)->values();
        $mapped = collect($this->mappingView($school, $grade)['columns'])->where('linked', true)->pluck('index')->all();

        return [
            'grade' => $grade, 'columns' => array_map(fn ($c, $j) => ['index' => $j, 'name' => $c['name'], 'mapped' => in_array($j, $mapped, true)], $st['subjects'], array_keys($st['subjects'])),
            'deadline_send' => $school->setting('leger.deadline_send') ?: null, 'deadline_print' => $school->setting('leger.deadline_print') ?: null,
            'classes' => $classes->map(function (Classroom $c) use ($school, $st) {
                $info = collect($this->sheetInfo($school, $c)['columns'] ?? [])->keyBy('index');
                $cells = array_map(fn ($j) => $info->has($j) ? ['state' => $info[$j]['state'], 'items' => $info[$j]['items']] : ['state' => 'manual', 'items' => []], array_keys($st['subjects']));

                return ['id' => $c->id, 'name' => $c->name, 'homeroom' => $c->homeroomTeacher?->name, 'cells' => $cells,
                    'linked' => $info->count(), 'accepted' => $info->where('state', 'accepted')->count()];
            })->all(),
        ];
    }

    /** Ingatkan guru yang belum mengirim (semua kelas tingkat itu, atau satu kelas). @return int guru */
    public function remind(School $school, ?string $grade = null, ?int $classroomId = null): int
    {
        $classes = Classroom::query()->when($grade !== null, fn ($q) => $q->where('grade', $grade))->when($classroomId, fn ($q, $id) => $q->whereKey($id))->get();
        $teachers = [];
        foreach ($classes as $c) {
            foreach ($this->sheetInfo($school, $c)['columns'] ?? [] as $col) {
                foreach ($col['items'] as $it) {
                    if (in_array($it['status'], ['none', 'draft', LegerSubmission::RETURNED], true)) {
                        if ($it['teacher_id']) {
                            $teachers[$it['teacher_id']][] = $it['subject'].' '.$c->name;
                        }
                    }
                }
            }
        }
        if (! $teachers) {
            return 0;
        }
        $users = \App\Models\Teacher::query()->with('user')->whereKey(array_keys($teachers))->get();
        $deadline = $school->setting('leger.deadline_send');
        foreach ($users as $t) {
            $list = array_values(array_unique($teachers[$t->id] ?? []));
            if (! $t->user) {
                continue;
            }
            $this->notifier->send([$t->user], 'leger', 'Kirim nilai ke Leger Rapor'.($deadline ? ' (tenggat '.Carbon::parse($deadline)->translatedFormat('j M').')' : ''),
                count($list).' daftar nilai belum dikirim: '.implode(', ', array_slice($list, 0, 4)).(count($list) > 4 ? ', …' : ''), '#/nilai');
        }

        return $users->count();
    }

    /** Pengingat H-2 tenggat (dipanggil lifecycle:daily). */
    public function dailyReminders(School $school, \DateTimeInterface $today): array
    {
        if (! $this->enabled($school)) {
            return [];
        }
        $done = [];
        $day = Carbon::parse($today)->startOfDay();
        $send = $school->setting('leger.deadline_send');
        if ($send && (int) round($day->diffInDays(Carbon::parse($send)->startOfDay(), false)) === 2) {
            $done['send'] = $this->remind($school);
        }
        $print = $school->setting('leger.deadline_print');
        if ($print && (int) round($day->diffInDays(Carbon::parse($print)->startOfDay(), false)) === 2) {
            $n = 0;
            Classroom::query()->whereNotNull('homeroom_teacher_id')->with('homeroomTeacher.user')->get()->each(function (Classroom $c) use ($school, &$n) {
                $info = $this->sheetInfo($school, $c);
                $pending = collect($info['columns'] ?? [])->where('state', '!=', 'accepted')->count();
                if ($pending && $c->homeroomTeacher?->user) {
                    $this->notifier->send([$c->homeroomTeacher->user], 'leger', 'Rapor '.$c->name.' dicetak 2 hari lagi', $pending.' mapel belum diterima di Leger Rapor.', '#/leger?kelas='.$c->id);
                    $n++;
                }
            });
            $done['print'] = $n;
        }

        return $done;
    }

    // ── Notifikasi ───────────────────────────────────────────────────

    private function notifyReceivers(Classroom $c, string $title, string $body): void
    {
        $c->loadMissing('homeroomTeacher.user');
        $users = $c->homeroomTeacher?->user ? [$c->homeroomTeacher->user] : User::query()->where('role', Role::Admin->value)->where('is_active', true)->get();
        rescue(fn () => $this->notifier->send($users, 'leger', $title, $body, '#/leger?kelas='.$c->id));
    }

    private function notifyTeacher(LegerSubmission $sub, string $title, string $body): void
    {
        $u = $sub->book?->teacher?->user;
        if ($u) {
            rescue(fn () => $this->notifier->send([$u], 'leger', $title, $body, '#/nilai?b='.$sub->grade_book_id));
        }
    }
}
