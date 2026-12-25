<?php

namespace App\Services\Grades;

use App\Models\Assignment;
use App\Models\AssignmentDone;
use App\Models\CbtAttempt;
use App\Models\CbtExam;
use App\Models\CbtExamClass;
use App\Models\GradeBook;
use App\Models\GradeEntry;
use App\Models\School;
use App\Models\Student;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sinkron nilai Penugasan → Daftar Nilai Sumatif, berdasarkan JUDUL tugas.
 *
 *   "LM 1", "LM1 - Teks Prosedur", "Lingkup Materi 2"  → kolom LM 1 / LM 2
 *   judul sama persis dengan nama lingkup materi        → kolom LM tersebut
 *   "STS Praktik" / "STS Non Tes" · "STS Tes" / "STS"   → STS Praktik · STS Tes  (PTS = STS)
 *   "SAS Praktik" / "SAS Non Tes" · "SAS Tes" / "SAS"   → SAS Praktik · SAS Tes  (PAS = SAS)
 *
 * Tugas dicocokkan dengan buku nilai milik guru yang sama, kelas sama, mapel sama, dan tenggatnya
 * berada di semester buku nilai. Beberapa tugas ke kolom yang sama → nilai kolom = rerata nilai tugas siswa itu.
 * Siswa yang belum dinilai di tugas tersebut tidak diubah (nilai manual guru tetap).
 *
 * Sumber kedua: CBT (16 Des 2026). Nilai akhir ujian CBT terbit masuk ke buku nilai guru pemiliknya:
 *   Ulangan Harian → LM pilihan guru pembuat (cbt_exams.grade_lm), buku milik guru pembuat;
 *   PTS → STS, SAS → SAS, kolom Tes (bawaan) / Praktik / tidak dimasukkan — dipilih guru pengampu di Daftar Nilai
 *   (cbt_exam_classes.grade_target), buku milik guru penilai essay kelas itu (= pengampu dari Jadwal KBM).
 * Tugas & ujian CBT ke kolom yang sama ikut dirata-rata bersama.
 */
class AssignmentGradeSync
{
    public const FIELDS = ['sts_nontes', 'sts_tes', 'sas_nontes', 'sas_tes'];

    public function __construct(private TenantContext $tenant) {}

    /** Kolom tujuan dari judul tugas: "lm0".."lm9", "sts_nontes", "sts_tes", "sas_nontes", "sas_tes" atau null. */
    public static function target(string $title, array $lmLabels = []): ?string
    {
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $title)));
        if ($t === '') {
            return null;
        }
        if (preg_match('/(?<![\p{L}\p{N}])(?:lm|lingkup materi)\s*[-.:#]?\s*0*(\d{1,2})(?!\d)/u', $t, $m)) {
            $i = (int) $m[1];

            return $i >= 1 && $i <= GradeBook::MAX_LM ? 'lm'.($i - 1) : null;
        }
        if (preg_match('/(?<![\p{L}\p{N}])(sts|pts|sas|pas)(?![\p{L}\p{N}])/u', $t, $m)) {
            $exam = in_array($m[1], ['sts', 'pts'], true) ? 'sts' : 'sas';
            $praktik = preg_match('/praktik|praktek|non\s*-?\s*tes|nontes|non-test|non test/u', $t);

            return $exam.($praktik ? '_nontes' : '_tes');
        }
        foreach (array_values($lmLabels) as $i => $label) {
            $l = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $label)));
            if ($l !== '' && $l === $t && $i < GradeBook::MAX_LM) {
                return 'lm'.$i;
            }
        }

        return null;
    }

    /** Nama kolom untuk tampilan: "LM 1", "STS Praktik", "SAS Tes". */
    public static function label(?string $col): ?string
    {
        if ($col === null) {
            return null;
        }
        if (str_starts_with($col, 'lm')) {
            return 'LM '.((int) substr($col, 2) + 1);
        }

        return strtoupper(substr($col, 0, 3)).(str_ends_with($col, '_nontes') ? ' Praktik' : ' Tes');
    }

    /** Tanggal awal & akhir (Y-m-d) satu periode, mis. "Gasal 2026/2027". */
    public static function termRange(School $school, string $term): array
    {
        [$sem, $year] = explode(' ', $term, 2) + [1 => $school->currentAcademicYear()];
        [$a, $b] = $school->academicYearRange($year);
        $cal = $school->semesterCalendar();
        if ($cal && ($cal['year'] ?? null) === $year) {
            // Libur di antara Gasal & Genap ikut Genap, agar setiap tanggal tahun ajaran punya periode.
            $genap = CarbonImmutable::parse($cal['gasal_end'])->addDay()->toDateString();

            return $sem === 'Genap' ? [$genap, max($cal['genap_end'], $b)] : [min($cal['gasal_start'], $a), $cal['gasal_end']];
        }
        $mid = CarbonImmutable::parse($a)->addMonths(6);

        return $sem === 'Genap' ? [$mid->toDateString(), $b] : [$a, $mid->subDay()->toDateString()];
    }

    /** Periode ("Gasal 2026/2027") tempat tanggal tenggat jatuh. */
    public static function termOf(School $school, string $date): string
    {
        $year = $school->currentAcademicYear();
        for ($k = 0; $k < 3; $k++) { // tahun berjalan, lalu mundur bila tugas lama
            [$a, $b] = $school->academicYearRange($year);
            if ($date >= $a && $date <= $b) {
                [, $gb] = self::termRange($school, 'Gasal '.$year);

                return ($date <= $gb ? 'Gasal ' : 'Genap ').$year;
            }
            [$y1] = explode('/', $year);
            $year = $date < $a ? (((int) $y1 - 1).'/'.(int) $y1) : ((int) $y1 + 1).'/'.((int) $y1 + 2);
        }

        return $school->currentTerm();
    }

    /** Tugas yang tertaut ke buku nilai, dikelompokkan per kolom tujuan. @return Collection<string, Collection<int, Assignment>> */
    public function linked(GradeBook $book): Collection
    {
        [$from, $to] = self::termRange($this->tenant->get(), $book->term);
        $subject = mb_strtolower(trim($book->subject));
        $labels = (array) ($book->lm_labels ?? []);

        return Assignment::query()->where('teacher_id', $book->teacher_id)->where('classroom_id', $book->classroom_id)
            ->whereBetween('due_date', [$from, $to])->orderBy('due_date')->orderBy('id')->get()
            ->filter(fn (Assignment $a) => mb_strtolower(trim((string) $a->subject)) === $subject)
            ->map(fn (Assignment $a) => [$a, self::target($a->title, $labels)])
            ->filter(fn ($x) => $x[1] !== null)
            ->groupBy(fn ($x) => $x[1])
            ->map(fn ($g) => $g->map(fn ($x) => $x[0])->values());
    }

    /** Tanggal ujian CBT (zona waktu sekolah). */
    private function examDate(CbtExam $e): string
    {
        return CarbonImmutable::instance($e->starts_at)->setTimezone($this->tenant->get()?->timezone ?: 'Asia/Jakarta')->toDateString();
    }

    /** Pemilik buku nilai untuk satu kelas ujian: UH = guru pembuat, PTS/SAS = guru penilai essay (pengampu). */
    private static function cbtOwner(CbtExam $e, CbtExamClass $c): ?int
    {
        $id = $e->isUh() ? $e->teacher_id : $c->essay_grader_id;

        return $id ? (int) $id : null;
    }

    /**
     * Ujian CBT terbit (UH/PTS/SAS) milik guru buku ini, kelas & mapel sama, jadwalnya di semester buku.
     *
     * @return Collection<int, array{exam: CbtExam, class: CbtExamClass, col: ?string}> col null = tidak dimasukkan
     */
    public function cbtLinked(GradeBook $book): Collection
    {
        [$from, $to] = self::termRange($this->tenant->get(), $book->term);
        $subject = mb_strtolower(trim($book->subject));

        return CbtExamClass::query()->where('classroom_id', $book->classroom_id)
            ->whereHas('exam', fn ($e) => $e->where('status', 'terbit')->whereIn('kind', ['uh', 'pts', 'pas']))
            ->with('exam')->get()
            ->filter(function (CbtExamClass $c) use ($book, $subject, $from, $to) {
                $e = $c->exam;
                if (mb_strtolower(trim((string) $e->subject)) !== $subject || self::cbtOwner($e, $c) !== (int) $book->teacher_id) {
                    return false;
                }
                $d = $this->examDate($e);

                return $d >= $from && $d <= $to;
            })
            ->sortBy(fn ($c) => $c->exam->starts_at)
            ->map(fn (CbtExamClass $c) => ['exam' => $c->exam, 'class' => $c, 'col' => $c->exam->gradeColumn($c)])->values();
    }

    /** Ringkasan tautan untuk tampilan: kolom → [{id, title, graded, source: tugas|cbt}]. */
    public function links(GradeBook $book): array
    {
        $L = $this->linked($book);
        $ids = $L->flatten()->pluck('id');
        $graded = AssignmentDone::query()->whereIn('assignment_id', $ids)->whereNotNull('graded_at')->whereNotNull('score')
            ->selectRaw('assignment_id, count(*) n')->groupBy('assignment_id')->pluck('n', 'assignment_id');
        $out = $L->map(fn ($g) => $g->map(fn ($a) => ['id' => $a->id, 'title' => $a->title, 'graded' => (int) ($graded[$a->id] ?? 0), 'source' => 'tugas'])->all())->all();
        foreach ($this->cbt($book) as $x) {
            if ($x['col_key']) {
                $out[$x['col_key']][] = ['id' => $x['exam_id'], 'title' => $x['kind_label'].' · '.$x['title'], 'graded' => $x['graded'], 'source' => 'cbt'];
            }
        }

        return $out;
    }

    /** Daftar ujian CBT tertaut untuk kartu "Terhubung dengan CBT" (termasuk yang tidak dimasukkan). */
    public function cbt(GradeBook $book): array
    {
        $C = $this->cbtLinked($book);
        $done = CbtAttempt::query()->whereIn('cbt_exam_id', $C->pluck('exam.id'))->where('classroom_id', $book->classroom_id)->whereNotNull('final_score')
            ->selectRaw('cbt_exam_id, count(*) n')->groupBy('cbt_exam_id')->pluck('n', 'cbt_exam_id');
        $pending = CbtAttempt::query()->whereIn('cbt_exam_id', $C->pluck('exam.id'))->where('classroom_id', $book->classroom_id)->where('status', 'selesai')->whereNull('final_score')
            ->selectRaw('cbt_exam_id, count(*) n')->groupBy('cbt_exam_id')->pluck('n', 'cbt_exam_id');

        return $C->map(fn ($x) => [
            'class_id' => $x['class']->id, 'exam_id' => $x['exam']->id, 'title' => $x['exam']->title, 'code' => $x['exam']->code,
            'kind' => $x['exam']->kind, 'kind_label' => $x['exam']->kindLabel(), 'date' => $this->examDate($x['exam']),
            'col_key' => $x['col'], 'column' => self::label($x['col']), 'target' => $x['exam']->isUh() ? null : $x['class']->target(),
            'choosable' => ! $x['exam']->isUh(), 'graded' => (int) ($done[$x['exam']->id] ?? 0), 'pending' => (int) ($pending[$x['exam']->id] ?? 0),
        ])->all();
    }

    /** Buku nilai tujuan satu kelas ujian (dibuat bila $create dan belum ada). null bila tanpa pemilik / semester dikunci. */
    public function bookForCbt(CbtExam $exam, CbtExamClass $class, bool $create = true): ?GradeBook
    {
        $school = $this->tenant->get();
        $owner = self::cbtOwner($exam, $class);
        if (! $school || ! $owner) {
            return null;
        }
        $term = self::termOf($school, $this->examDate($exam));
        if ($school->termLocked($term)) {
            return null;
        }
        $subject = mb_strtolower(trim((string) $exam->subject));
        $book = GradeBook::query()->where('teacher_id', $owner)->where('classroom_id', $class->classroom_id)->where('term', $term)->get()
            ->first(fn ($b) => mb_strtolower(trim($b->subject)) === $subject);
        if (! $book && $create) {
            $col = $exam->gradeColumn($class);
            $book = GradeBook::create(['teacher_id' => $owner, 'classroom_id' => $class->classroom_id, 'subject' => trim((string) $exam->subject), 'term' => $term,
                'phase' => GradeBook::guessPhase($class->classroom, $school),
                'lm_count' => max(5, $col && str_starts_with($col, 'lm') ? (int) substr($col, 2) + 1 : 0)]);
        }

        return $book;
    }

    /** Dipanggil saat nilai akhir CBT siswa keluar / berubah: hanya baris siswa itu di kolom ujian itu. */
    public function syncAttempt(CbtAttempt $a): ?GradeBook
    {
        $exam = $a->exam;
        if (! $exam || $exam->status !== 'terbit' || $a->final_score === null || ! $a->classroom_id) {
            return null;
        }
        $class = CbtExamClass::query()->where('cbt_exam_id', $exam->id)->where('classroom_id', $a->classroom_id)->first();
        $col = $class ? $exam->gradeColumn($class) : null;
        $book = $col ? $this->bookForCbt($exam, $class) : null;
        if (! $book) {
            return null;
        }
        $this->syncBook($book, [$col], [], $exam->isUh() ? $exam->created_by : null, [$a->student_id]);

        return $book;
    }

    /**
     * Tarik ulang satu kelas ujian (mis. penilai/pemilik diganti admin, sesi siswa direset).
     *
     * @param  list<int>  $clear  siswa yang nilainya hilang (sesi direset) → sel dikosongkan bila tak ada sumber lain
     */
    public function syncExamClass(CbtExam $exam, CbtExamClass $class, array $clear = [], ?int $by = null): void
    {
        $col = $exam->gradeColumn($class);
        $book = $col ? $this->bookForCbt($exam, $class, ! $clear) : null;
        if ($book) {
            $this->syncBook($book, [$col], $clear, $by, $clear ?: null);
        }
    }

    /**
     * Isi kolom buku nilai dari nilai tugas yang tertaut.
     *
     * @param  list<string>|null  $only  hanya kolom ini (null = semua)
     * @param  list<int>  $clear  siswa yang nilainya baru dihapus di tugas/CBT → kosongkan sel bila tak ada sumber lain
     * @param  list<int>|null  $onlyStudents  hanya baris siswa ini (null = semua)
     * @return array{cells:int, columns:list<string>}
     */
    public function syncBook(GradeBook $book, ?array $only = null, array $clear = [], ?int $by = null, ?array $onlyStudents = null): array
    {
        if ($this->tenant->get()->termLocked($book->term)) {
            return ['cells' => 0, 'columns' => []];
        }
        $L = $this->linked($book);
        $C = $this->cbtLinked($book)->filter(fn ($x) => $x['col'] !== null)->groupBy('col');
        if ($only !== null) {
            $L = $L->only($only);
            $C = $C->only($only);
        }
        $cols = $L->keys()->merge($C->keys())->merge($clear ? ($only ?? []) : [])->unique()->values();
        if ($cols->isEmpty()) {
            return ['cells' => 0, 'columns' => []];
        }
        $done = AssignmentDone::query()->whereIn('assignment_id', $L->flatten()->pluck('id'))->whereNotNull('graded_at')->whereNotNull('score')
            ->get(['assignment_id', 'student_id', 'score'])->groupBy('assignment_id');
        $members = Student::query()->where('classroom_id', $book->classroom_id)->pluck('id')->flip();

        $tries = CbtAttempt::query()->whereIn('cbt_exam_id', $C->flatten(1)->pluck('exam.id'))->where('classroom_id', $book->classroom_id)
            ->where('status', 'selesai')->whereNotNull('final_score')->get(['cbt_exam_id', 'student_id', 'final_score'])->groupBy('cbt_exam_id');

        // kolom → siswa → rerata nilai tugas & ujian CBT
        $values = [];
        foreach ($cols as $col) {
            $per = [];
            foreach ($L->get($col, collect()) as $a) {
                foreach ($done->get($a->id, collect()) as $d) {
                    if ($members->has($d->student_id)) {
                        $per[$d->student_id][] = (float) $d->score;
                    }
                }
            }
            foreach ($C->get($col, collect()) as $x) {
                foreach ($tries->get($x['exam']->id, collect()) as $t) {
                    if ($members->has($t->student_id)) {
                        $per[$t->student_id][] = (float) $t->final_score;
                    }
                }
            }
            $values[$col] = array_map(fn ($v) => round(array_sum($v) / count($v), 2), $per);
            foreach ($clear as $sid) {
                if (! isset($values[$col][$sid]) && $members->has($sid)) {
                    $values[$col][$sid] = null;
                }
            }
        }

        $cells = 0;
        DB::transaction(function () use ($book, $values, &$cells, $by, $onlyStudents) {
            $entries = GradeEntry::query()->where('grade_book_id', $book->id)->get()->keyBy('student_id');
            $students = collect($values)->flatMap(fn ($v) => array_keys($v))->unique()
                ->when($onlyStudents !== null, fn ($c) => $c->intersect($onlyStudents));
            $maxLm = 0;
            foreach ($students as $sid) {
                $e = $entries->get($sid) ?? new GradeEntry(['grade_book_id' => $book->id, 'student_id' => $sid]);
                $lm = array_pad(array_slice(array_values((array) ($e->lm ?? [])), 0, GradeBook::MAX_LM), GradeBook::MAX_LM, null);
                $changed = false;
                foreach ($values as $col => $per) {
                    if (! array_key_exists($sid, $per)) {
                        continue;
                    }
                    $v = $per[$sid];
                    if (str_starts_with($col, 'lm')) {
                        $i = (int) substr($col, 2);
                        $maxLm = max($maxLm, $i + 1);
                        if ($lm[$i] === null ? $v !== null : ($v === null || (float) $lm[$i] !== $v)) {
                            $lm[$i] = $v;
                            $changed = true;
                        }
                    } elseif ($e->{$col} === null ? $v !== null : ($v === null || (float) $e->{$col} !== $v)) {
                        $e->{$col} = $v;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $e->lm = $lm;
                    $e->updated_by = $by ?? $e->updated_by;
                    $e->save();
                    $cells++;
                }
            }
            foreach (array_keys($values) as $col) {
                if (str_starts_with($col, 'lm')) {
                    $maxLm = max($maxLm, (int) substr($col, 2) + 1);
                }
            }
            if ($maxLm > $book->lm_count) {
                $book->lm_count = $maxLm; // tugas "LM 6" otomatis menambah kolom LM
            }
            $book->touch();
        });

        return ['cells' => $cells, 'columns' => array_keys($values)];
    }

    /**
     * Dipanggil setelah guru memberi/menghapus nilai tugas: buku nilai yang cocok (dibuat bila belum ada) ikut diperbarui.
     *
     * @param  list<int>  $clear
     */
    public function syncAssignment(Assignment $a, array $clear = [], ?int $by = null): ?GradeBook
    {
        $school = $this->tenant->get();
        $term = self::termOf($school, $a->due_date->format('Y-m-d'));
        if ($school->termLocked($term)) {
            return null;
        }
        $subject = mb_strtolower(trim((string) $a->subject));
        $book = GradeBook::query()->where('teacher_id', $a->teacher_id)->where('classroom_id', $a->classroom_id)->where('term', $term)->get()
            ->first(fn ($b) => mb_strtolower(trim($b->subject)) === $subject);
        $col = self::target($a->title, (array) ($book?->lm_labels ?? []));
        if (! $col) {
            return null;
        }
        if (! $book) {
            $book = GradeBook::create(['teacher_id' => $a->teacher_id, 'classroom_id' => $a->classroom_id, 'subject' => trim((string) $a->subject), 'term' => $term,
                'phase' => GradeBook::guessPhase($a->classroom, $school), 'lm_count' => 5]);
        }
        $this->syncBook($book, [$col], $clear, $by);

        return $book;
    }
}
