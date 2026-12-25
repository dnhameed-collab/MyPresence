<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\LegerDistribution;
use App\Models\LegerEntry;
use App\Models\School;
use App\Models\Student;
use App\Services\Import\SpreadsheetReader;
use App\Tenancy\TenantFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Leger rapor (alur prototipe, master LEGER_RAPOR.xlsx 4 sheet: DATA → CAPAIAN MATERI → nilai → RAPORT):
 * - Admin: semester & tahun ajaran, kepala sekolah, master struktur (bawaan atau unggah .xlsx), distribusi ke wali kelas.
 * - Master per tingkat (10 Des 2026): tiap tingkat (X/XI/XII) boleh punya master sendiri (settings.leger.grades[tingkat]);
 *   wali kelas otomatis memakai master tingkat kelasnya. Dua format master dikenali:
 *     · "tingkat"  : sheet leger · Capaian Materi · RAPOR (· Kokurikuler) — capaian dibentuk dari predikat nilai
 *                    (≥90 sangat baik, ≥80 baik, ≥70 cukup) + teks capaian materi per mapel.
 *     · "per siswa": sheet DATA · CAPAIAN MATERI · NILAI · RAPORT — capaian "sangat/belum dipahami" per siswa.
 *   Tanpa master tingkat → master lama satu sekolah (settings.leger.structure) → struktur bawaan.
 * - Wali kelas: isi nilai akhir per mapel dan capaian (sangat/belum dipahami).
 * - Ekstrakurikuler (22 Des 2026): predikat dari koordinator langsung masuk saat dikirim (ExtracurricularService::sendGrades), nama
 *   mengikuti master. Wali kelas hanya mengisi ekskul yang tidak punya koordinator di menu Ekstrakurikuler.
 * - Ketidakhadiran: otomatis dari rekap absensi semester (AttendanceRecap::absences); angka yang diketik wali kelas menang.
 * - Rerata, jumlah, ranking dihitung otomatis; RAPORT per siswa siap cetak.
 */
class LegerService
{
    public const REQUIRED_SHEETS = ['data', 'capaian materi', 'nilai', 'raport'];

    /** Format master "tingkat" (MASTER RAPOR KELAS X/XI). */
    public const GRADE_SHEETS = ['leger', 'capaian materi', 'rapor'];

    public const MODE_PREDICATE = 'predikat';

    public const MODE_PER_STUDENT = 'per_siswa';

    public function __construct(private TenantFiles $files) {}

    // ── Pengaturan & struktur ────────────────────────────────────────

    public function settings(School $school): array
    {
        $s = (array) $school->setting('leger', []);

        return [
            // Satu sumber periode: tahun ajaran & semester sekolah (menu Tahun Ajaran).
            'semester' => $school->currentSemester(),
            'year' => $school->currentAcademicYear(),
            'principal_name' => $s['principal_name'] ?? '',
            'principal_nip' => $s['principal_nip'] ?? '',
            'city' => $s['city'] ?? '',
            'report_date' => $s['report_date'] ?? '',
            'deadline_send' => $s['deadline_send'] ?? '',
            'deadline_print' => $s['deadline_print'] ?? '',
            'master_name' => $s['master_name'] ?? null,
            'master_uploaded_at' => $s['master_uploaded_at'] ?? null,
        ];
    }

    public function term(School $school): string
    {
        return $school->currentTerm();
    }

    /**
     * Semester disimpan ke periode sekolah (berlaku untuk semua modul). Tahun ajaran tidak bisa diganti dari sini:
     * pergantian tahun lewat Tutup Tahun Ajaran agar kenaikan kelas, riwayat, dan arsip tetap sinkron.
     */
    public function saveSettings(School $school, array $d): void
    {
        if (array_key_exists('year', $d) && trim((string) $d['year']) !== '' && trim((string) $d['year']) !== $school->currentAcademicYear()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['year' => 'Tahun ajaran berjalan '.$school->currentAcademicYear().'. Ganti tahun ajaran lewat menu Tahun Ajaran (Tutup Tahun Ajaran), bukan dari Leger.']);
        }
        $settings = $school->settings ?? [];
        if (in_array($d['semester'] ?? null, ['Gasal', 'Genap'], true)) {
            $settings['semester'] = $d['semester'];
        }
        unset($settings['leger']['semester'], $settings['leger']['year']);
        foreach (['principal_name', 'principal_nip', 'city', 'report_date', 'deadline_send', 'deadline_print'] as $k) {
            if (array_key_exists($k, $d)) {
                data_set($settings, 'leger.'.$k, trim((string) $d[$k]));
            }
        }
        $school->forceFill(['settings' => $settings])->save();
    }

    /**
     * Struktur master yang berlaku untuk satu kelas (mengikuti tingkatnya) atau, tanpa kelas, master umum sekolah.
     *
     * @return array{subjects:list<array{name:string,group:string,mastered:string,needs:string}>,extracurriculars:list<string>,mode:string,grade:?string,source:string,master_name:?string,master_uploaded_at:?string}
     */
    public function structure(School $school, ?Classroom $c = null): array
    {
        return $this->structureForGrade($school, $c?->grade);
    }

    public function structureForGrade(School $school, ?string $grade): array
    {
        $byGrade = $grade !== null && $grade !== '' ? $school->setting('leger.grades.'.$grade) : null;
        if (is_array($byGrade) && ! empty($byGrade['subjects'])) {
            return $this->normalize($byGrade + ['source' => 'master tingkat '.$grade.' ('.($byGrade['master_name'] ?? 'xlsx').')'], $grade);
        }
        $custom = $school->setting('leger.structure');
        if (is_array($custom) && ! empty($custom['subjects'])) {
            return $this->normalize($custom + ['source' => 'master sekolah ('.($school->setting('leger.master_name') ?? 'xlsx').')',
                'master_name' => $school->setting('leger.master_name'), 'master_uploaded_at' => $school->setting('leger.master_uploaded_at')], null);
        }
        $d = json_decode((string) file_get_contents(resource_path('leger/default.json')), true);

        return $this->normalize(['subjects' => $d['subjects'], 'extracurriculars' => $d['extracurriculars'], 'source' => 'bawaan MyPresence'], null);
    }

    /** Lengkapi struktur lama: kelompok mapel (6 pertama umum, sisanya kejuruan, seperti rapor lama) dan mode capaian. */
    private function normalize(array $st, ?string $grade): array
    {
        $st['subjects'] = array_values(array_map(fn ($sub, $j) => [
            'name' => (string) $sub['name'],
            'group' => (string) (($sub['group'] ?? '') !== '' ? $sub['group'] : ($j < 6 ? 'Mata Pelajaran Umum' : 'Mata Pelajaran Kejuruan')),
            'mastered' => (string) ($sub['mastered'] ?? ''), 'needs' => (string) ($sub['needs'] ?? ''),
        ], $st['subjects'], array_keys($st['subjects'])));
        $st['extracurriculars'] = array_values(array_map('strval', $st['extracurriculars'] ?? []));
        $st['mode'] = in_array($st['mode'] ?? null, [self::MODE_PREDICATE, self::MODE_PER_STUDENT], true) ? $st['mode'] : self::MODE_PER_STUDENT;
        $st['grade'] = $grade;
        $st['master_name'] ??= null;
        $st['master_uploaded_at'] ??= null;

        return $st;
    }

    /** Ringkasan master per tingkat untuk admin: kelas, wali, dan status distribusi tingkat itu. */
    public function gradesOverview(School $school): array
    {
        $term = $this->term($school);
        $dist = LegerDistribution::query()->where('term', $term)->get()->keyBy('classroom_id');
        $classes = Classroom::query()->get(['id', 'grade', 'homeroom_teacher_id'])->groupBy(fn ($c) => (string) $c->grade);

        return array_map(function (string $g) use ($school, $classes, $dist) {
            $st = $this->structureForGrade($school, $g);
            $cs = $classes->get($g, collect());

            return [
                'grade' => $g, 'own' => is_array($school->setting('leger.grades.'.$g)), 'source' => $st['source'], 'mode' => $st['mode'],
                'master_name' => $st['master_name'], 'master_uploaded_at' => $st['master_uploaded_at'],
                'subjects' => $st['subjects'], 'extracurriculars' => $st['extracurriculars'],
                'classes' => $cs->count(), 'homerooms' => $cs->whereNotNull('homeroom_teacher_id')->count(),
                'distributed' => $cs->filter(fn ($c) => ($d = $dist->get($c->id)) && $c->homeroom_teacher_id && $d->teacher_id === $c->homeroom_teacher_id)->count(),
            ];
        }, $school->grades());
    }

    /**
     * Ganti master dari .xlsx. $grade = tingkat (X/XI/XII, 7/8/9, ...) → master khusus tingkat itu; null → master umum sekolah.
     * Nilai yang sudah diisi wali pada periode berjalan dipetakan ulang menurut nama mapel/ekskul, jadi tidak bergeser kolom.
     */
    public function uploadMaster(School $school, UploadedFile $file, ?string $grade = null): array
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
            throw ValidationException::withMessages(['file' => 'Master harus berformat .xlsx.']);
        }
        if ($grade !== null && ! in_array($grade, $school->grades(), true)) {
            throw ValidationException::withMessages(['grade' => 'Tingkat '.$grade.' tidak dikenal untuk jenjang sekolah ini.']);
        }
        $sheets = collect(app(SpreadsheetReader::class)->read($file->getRealPath(), 'xlsx', true))->mapWithKeys(fn ($rows, $name) => [mb_strtolower(trim($name)) => $rows]);
        $structure = $this->parseMaster($sheets->all());
        if (! $structure['subjects']) {
            throw ValidationException::withMessages(['file' => 'Tidak ada mata pelajaran yang terbaca dari master.']);
        }

        $before = $grade === null ? null : $this->structureForGrade($school, $grade);
        $beforeAll = $grade === null ? collect($school->grades())->mapWithKeys(fn ($g) => [$g => $this->structureForGrade($school, $g)]) : null;
        $meta = ['master_name' => mb_substr($file->getClientOriginalName(), 0, 120), 'master_uploaded_at' => now()->toIso8601String()];
        $settings = $school->settings ?? [];
        if ($grade === null) {
            data_set($settings, 'leger.structure', $structure);
            data_set($settings, 'leger.master_name', $meta['master_name']);
            data_set($settings, 'leger.master_uploaded_at', $meta['master_uploaded_at']);
        } else {
            data_set($settings, 'leger.grades.'.$grade, $structure + $meta);
        }
        $school->forceFill(['settings' => $settings])->save();

        if ($grade !== null) {
            $this->remapEntries($school, $before, $this->structureForGrade($school, $grade), $grade);
        } else {
            foreach ($beforeAll as $g => $old) {
                $this->remapEntries($school, $old, $this->structureForGrade($school, $g), $g);
            }
        }

        return $structure;
    }

    public function resetMaster(School $school, ?string $grade = null): void
    {
        $before = $grade === null ? null : $this->structureForGrade($school, $grade);
        $settings = $school->settings ?? [];
        if ($grade === null) {
            foreach (['structure', 'master_name', 'master_uploaded_at'] as $k) {
                unset($settings['leger'][$k]);
            }
        } else {
            unset($settings['leger']['grades'][$grade]);
        }
        $school->forceFill(['settings' => $settings])->save();
        if ($grade !== null) {
            $this->remapEntries($school, $before, $this->structureForGrade($school, $grade), $grade);
        }
    }

    /** Pindahkan isian leger periode berjalan ke urutan mapel/ekskul master baru (dicocokkan menurut nama). */
    private function remapEntries(School $school, array $old, array $new, string $grade): void
    {
        $key = fn ($n) => $this->norm($n);
        $oldS = array_map(fn ($s) => $key($s['name']), $old['subjects']);
        $newS = array_map(fn ($s) => $key($s['name']), $new['subjects']);
        $oldE = array_map($key, $old['extracurriculars']);
        $newE = array_map($key, $new['extracurriculars']);
        if ($oldS === $newS && $oldE === $newE) {
            return;
        }
        $ids = Classroom::query()->where('grade', $grade)->pluck('id');
        LegerEntry::query()->whereIn('classroom_id', $ids)->where('term', $this->term($school))->each(function (LegerEntry $e) use ($oldS, $newS, $oldE, $newE) {
            $pick = function (?array $vals, array $from, array $to, mixed $blank) {
                $vals = (array) $vals;

                return array_map(function ($name) use ($vals, $from, $blank) {
                    $i = array_search($name, $from, true);

                    return $i === false ? $blank : ($vals[$i] ?? $blank);
                }, $to);
            };
            $e->scores = $pick($e->scores, $oldS, $newS, null);
            // Capaian kosong → ikut teks bawaan master baru.
            $e->competencies = $pick($e->competencies, $oldS, $newS, null);
            $e->extras = $pick($e->extras, $oldE, $newE, '');
            $e->save();
        });
    }

    /** @param array<string, list<list<mixed>>> $sheets kunci nama sheet huruf kecil */
    private function parseMaster(array $sheets): array
    {
        $has = fn (array $need) => ! array_diff($need, array_keys($sheets));
        if ($has(self::GRADE_SHEETS)) {
            return $this->parseGradeFormat($sheets);
        }
        if ($has(self::REQUIRED_SHEETS)) {
            return $this->parseStudentFormat($sheets);
        }
        $miss = array_values(array_diff(self::REQUIRED_SHEETS, array_keys($sheets)));

        throw ValidationException::withMessages(['file' => 'Sheet wajib tidak ada: '.implode(', ', array_map('strtoupper', $miss)).'. Format yang dikenali: (1) leger · Capaian Materi · RAPOR, atau (2) DATA · CAPAIAN MATERI · NILAI · RAPORT.']);
    }

    private function norm(mixed $v): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', is_string($v) || is_numeric($v) ? (string) $v : '')));
    }

    private function text(mixed $v): string
    {
        $t = is_string($v) || is_numeric($v) ? trim(preg_replace('/\s+/u', ' ', (string) $v)) : '';

        return in_array($t, ['-', '#REF!', '#N/A', '0'], true) || str_starts_with($t, '=') ? '' : $t;
    }

    /** "A. KELOMPOK MATA PELAJARAN UMUM" / "Mata Pelajaran Kejuruan" / "C. MUATAN LOKAL" → label kelompok rapi, selain itu null. */
    private function groupLabel(mixed $v): ?string
    {
        $t = $this->text($v);
        if (! preg_match('/^(?:[A-H]\.\s*)?(?:kelompok\s+)?((?:mata\s+pelajaran|muatan)\b.*)$/iu', $t, $m)
            || in_array($this->norm($t), ['mata pelajaran', 'muatan pelajaran'], true)) {
            return null; // judul kolom tabel, bukan kelompok
        }

        return mb_convert_case(mb_strtolower(trim($m[1])), MB_CASE_TITLE);
    }

    /** Format MASTER RAPOR KELAS X/XI: urutan & kelompok dari RAPOR, teks dari Capaian Materi, ekskul dari header leger. */
    private function parseGradeFormat(array $sheets): array
    {
        $texts = [];
        $cmOrder = [];
        foreach ($sheets['capaian materi'] as $row) {
            $name = $this->text($row[1] ?? '');
            if ($name === '' || $this->norm($name) === 'mata pelajaran') {
                continue;
            }
            $texts[$this->norm($name)] = [$this->text($row[2] ?? ''), $this->text($row[3] ?? '')];
            $cmOrder[] = $name;
        }

        $subjects = [];
        $seen = [];
        $group = 'Mata Pelajaran Umum';
        foreach ($sheets['rapor'] as $row) {
            $a = $row[0] ?? '';
            $b = $this->text($row[1] ?? '');
            $na = $this->norm($a);
            if (in_array($na, ['kokurikuler', 'ekstrakurikuler', 'ketidakhadiran', 'no.'], true) && $subjects) {
                break;
            }
            if ($b === '' && ($g = $this->groupLabel($a))) {
                $group = $g;

                continue;
            }
            if (is_numeric($a) && $b !== '' && ! isset($seen[$this->norm($b)])) {
                $seen[$this->norm($b)] = true;
                $t = $texts[$this->norm($b)] ?? ['', ''];
                $subjects[] = ['name' => $b, 'group' => $group, 'mastered' => $t[0], 'needs' => $t[1]];
            }
        }
        // Mapel yang hanya ada di Capaian Materi tetap ikut (kelompok umum).
        foreach ($cmOrder as $name) {
            if (! isset($seen[$this->norm($name)])) {
                $t = $texts[$this->norm($name)];
                $subjects[] = ['name' => $name, 'group' => 'Mata Pelajaran Umum', 'mastered' => $t[0], 'needs' => $t[1]];
            }
        }

        $extras = [];
        foreach ($sheets['leger'] as $row) {
            $low = array_map(fn ($v) => $this->norm($v), $row);
            if (! in_array('nisn', $low, true)) {
                continue;
            }
            $from = array_search('peringkat', $low, true);
            $from = $from === false ? array_search('jumlah', $low, true) : $from;
            $to = null;
            foreach ($low as $i => $v) {
                if ($from !== false && $i > $from && in_array($v, ['izin', 'sakit', 'tanpa keterangan', 'kehadiran'], true)) {
                    $to = $i;
                    break;
                }
            }
            if ($from !== false) {
                foreach (array_slice($row, $from + 1, ($to ?? count($row)) - $from - 1) as $v) {
                    if (($t = $this->text($v)) !== '') {
                        $extras[] = $t;
                    }
                }
            }
            break;
        }

        return ['subjects' => $subjects, 'extracurriculars' => array_values(array_unique($extras)), 'mode' => self::MODE_PREDICATE];
    }

    /** Format DATA · CAPAIAN MATERI · NILAI · RAPORT (master lama & MASTER RAPOR KELAS XII). */
    private function parseStudentFormat(array $sheets): array
    {
        $nilai = $sheets['nilai'];
        $head = [];
        foreach (array_slice($nilai, 0, 5) as $row) {
            if (in_array('nisn', array_map(fn ($v) => $this->norm($v), $row), true)) {
                $head = array_map(fn ($v) => is_string($v) || is_numeric($v) ? trim(preg_replace('/\s+/u', ' ', (string) $v)) : '', $row);
                break;
            }
        }
        $low = array_map('mb_strtolower', $head);
        $a = array_search('nisn', $low, true);
        $b = $this->firstStarting($low, 'rata');
        $e = $this->firstStarting($low, 'ektra') ?? $this->firstStarting($low, 'ekstra');
        $f = $this->firstStarting($low, 'kehadiran');
        if ($a === false || $b === null || $b <= $a + 1) {
            throw ValidationException::withMessages(['file' => 'Sheet nilai harus berisi kolom NISN, lalu nama mapel, lalu "rata rata".']);
        }
        $names = array_values(array_filter(array_slice($head, $a + 1, $b - $a - 1), fn ($n) => $n !== ''));
        $extras = ($e !== null && $f !== null && $f > $e) ? array_values(array_filter(array_slice($head, $e + 1, $f - $e - 1))) : [];

        // Capaian: cocokkan judul kolom (sangat dipahami = kolom judul, belum dipahami = kolom sebelahnya); cadangan: posisi.
        $cm = $sheets['capaian materi'];
        $capHead = $cm[0] ?? [];
        $cap = $cm[2] ?? [];
        $byName = [];
        foreach ($capHead as $k => $v) {
            if (($n = $this->norm($v)) !== '' && ! in_array($n, ['nama', 'nisn', 'no'], true)) {
                $byName[$n] ??= [$this->text($cap[$k] ?? ''), $this->text($cap[$k + 1] ?? '')];
            }
        }

        // Kelompok & urutan dari RAPORT ("A. KELOMPOK MATA PELAJARAN UMUM", ...).
        $groups = [];
        $order = [];
        $group = null;
        $known = array_flip(array_map(fn ($n) => $this->norm($n), $names));
        foreach ($sheets['raport'] as $row) {
            foreach ($row as $v) {
                if ($g = $this->groupLabel($v)) {
                    $group = $g;
                    break;
                }
            }
            $n = $this->norm($row[2] ?? '');
            if ($group && isset($known[$n]) && ! isset($groups[$n])) {
                $groups[$n] = $group;
                $order[] = $n;
            }
        }
        $subjects = [];
        foreach ($names as $j => $name) {
            $n = $this->norm($name);
            $t = $byName[$n] ?? [$this->text($cap[3 + 2 * $j] ?? ''), $this->text($cap[4 + 2 * $j] ?? '')];
            $subjects[$n] = ['name' => $name, 'group' => $groups[$n] ?? '', 'mastered' => $t[0], 'needs' => $t[1]];
        }
        $sorted = [];
        foreach ($order as $n) {
            $sorted[] = $subjects[$n];
            unset($subjects[$n]);
        }

        return ['subjects' => array_values(array_merge($sorted, array_values($subjects))), 'extracurriculars' => array_values(array_unique($extras)), 'mode' => self::MODE_PER_STUDENT];
    }

    private function firstStarting(array $low, string $prefix): ?int
    {
        foreach ($low as $i => $v) {
            if (str_starts_with($v, $prefix)) {
                return $i;
            }
        }

        return null;
    }

    // ── Distribusi ───────────────────────────────────────────────────

    public function distribution(School $school, Classroom $c): ?LegerDistribution
    {
        return LegerDistribution::query()->where('classroom_id', $c->id)->where('term', $this->term($school))->first();
    }

    /** Terdistribusi DAN wali masih sama → wali boleh mengisi. */
    public function isActive(School $school, Classroom $c): bool
    {
        $d = $this->distribution($school, $c);

        return $d && $c->homeroom_teacher_id && $d->teacher_id === $c->homeroom_teacher_id;
    }

    public function distribute(School $school, Classroom $c): void
    {
        if (! $c->homeroom_teacher_id) {
            throw ValidationException::withMessages(['classroom_id' => 'Kelas '.$c->name.' belum punya wali kelas.']);
        }
        LegerDistribution::query()->updateOrCreate(['classroom_id' => $c->id, 'term' => $this->term($school)], ['teacher_id' => $c->homeroom_teacher_id, 'distributed_at' => now()]);
    }

    /** Distribusikan ke semua wali kelas, atau hanya kelas satu tingkat. @return int jumlah kelas */
    public function distributeMany(School $school, ?string $grade = null): int
    {
        $n = 0;
        Classroom::query()->whereNotNull('homeroom_teacher_id')->when($grade !== null, fn ($q) => $q->where('grade', $grade))->each(function ($c) use ($school, &$n) {
            $this->distribute($school, $c);
            $n++;
        });

        return $n;
    }

    public function withdraw(School $school, Classroom $c): void
    {
        LegerDistribution::query()->where('classroom_id', $c->id)->where('term', $this->term($school))->delete();
    }

    // ── Lembar kelas ─────────────────────────────────────────────────

    /** Rerata, jumlah, ranking (pengurai seri seperti prototipe: + (B.Indonesia + Matematika + B.Inggris)/300). */
    public function sheet(School $school, Classroom $c): array
    {
        $st = $this->structure($school, $c);
        $term = $this->term($school);
        $students = Student::query()->where('classroom_id', $c->id)->where('is_active', true)->orderBy('name')->get(['id', 'nis', 'nisn', 'name']);
        $entries = LegerEntry::query()->where('classroom_id', $c->id)->where('term', $term)->get()->keyBy('student_id');
        $tie = $this->tieIndexes($st['subjects']);
        $eks = $this->sentExtras($school, $st['extracurriculars'], $students->pluck('id'));
        $recap = app(AttendanceRecap::class)->absences($school, $c, $students->pluck('id'));

        $rows = $students->map(function (Student $s) use ($entries, $st, $tie, $eks, $recap) {
            $e = $entries->get($s->id);
            $scores = array_map(fn ($v) => $v === null || $v === '' ? null : (float) $v, array_pad(array_slice((array) ($e?->scores ?? []), 0, count($st['subjects'])), count($st['subjects']), null));
            $filled = array_values(array_filter($scores, fn ($v) => $v !== null));
            $sum = $filled ? array_sum($filled) : null;
            $key = $sum === null ? null : $sum + array_sum(array_map(fn ($i) => (float) ($scores[$i] ?? 0), $tie)) / 300;
            $competencies = array_map(fn ($sub, $j) => [
                (string) ($e?->competencies[$j][0] ?? $sub['mastered']), (string) ($e?->competencies[$j][1] ?? $sub['needs']),
            ], $st['subjects'], array_keys($st['subjects']));
            $extras = array_map(fn ($j) => (string) ($eks[$s->id][$j] ?? $e?->extras[$j] ?? ''), array_keys($st['extracurriculars']));
            $manual = array_map(fn ($j) => isset($e?->absences[$j]) ? (int) $e->absences[$j] : null, [0, 1, 2]);
            $auto = $recap['available'] ? ($recap['counts'][$s->id] ?? [0, 0, 0]) : null;
            $co = (string) ($e?->co_curricular ?? '');

            return [
                'student' => $s->only(['id', 'nis', 'nisn', 'name']),
                'scores' => $scores, 'average' => $filled ? round($sum / count($filled), 2) : null, 'sum' => $sum === null ? null : round($sum, 2), '_key' => $key,
                'competencies' => $competencies,
                'descriptions' => array_map(fn ($j) => $this->describe($st['mode'], $s->name, $scores[$j], $competencies[$j]), array_keys($st['subjects'])),
                'extras' => $extras,
                'extras_sent' => array_keys($eks[$s->id] ?? []), // indeks kolom yang nilainya dari koordinator (terkunci)
                'extras_text' => array_values(array_filter(array_map(fn ($name, $j) => $this->extraText($name, $extras[$j]), $st['extracurriculars'], array_keys($st['extracurriculars'])))),
                'absences' => array_map(fn ($j) => $manual[$j] ?? $auto[$j] ?? 0, [0, 1, 2]), // sakit, izin, tanpa keterangan
                'absences_manual' => $manual, 'absences_auto' => $auto,
                'co_curricular' => $co,
                'co_score' => is_numeric($co) ? (float) $co : null,
                'co_predicate' => $this->coPredicate($co),
                'co_text' => $this->coText($s->name, $co),
                'note' => (string) ($e?->homeroom_note ?? ''),
                'promotion' => $e?->promotion === 'tinggal' ? 'tinggal' : 'naik',
            ];
        });
        $keys = $rows->pluck('_key')->filter(fn ($k) => $k !== null);
        $rows = $rows->map(function ($r) use ($keys) {
            $r['rank'] = $r['_key'] === null ? null : 1 + $keys->filter(fn ($k) => $k > $r['_key'])->count();
            unset($r['_key']);

            return $r;
        });

        return ['structure' => $st, 'groups' => $this->groups($st), 'term' => $term, 'settings' => $this->settings($school), 'promotion' => $this->promotion($school, $c),
            'extras_linked' => $this->linkedExtras($st['extracurriculars']), 'attendance' => ['available' => $recap['available'], 'since' => $recap['since'], 'from' => $recap['from']], 'rows' => $rows->values()];
    }

    // ── Ekstrakurikuler ↔ kolom master ───────────────────────────────

    /** Kata-kata nama ekskul yang sudah diseragamkan: "BOLA VOLLY" → [bola, voli]; "Futsal & Sepak Bola" → [futsal, sepak, bola]. */
    private function extraWords(string $name): array
    {
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name));
        $s = preg_replace(['/\b(bola )?vol+e?y ?ball\b/u', '/\bvol+e?[yi]\b/u', '/\bpaskibraka\b/u', '/\bbela diri\b/u', '/\bolah raga\b/u', '/\bbulu tangkis\b/u', '/\b(dan|ekskul|ekstrakurikuler)\b/u'],
            ['bola voli', 'voli', 'paskibra', 'beladiri', 'olahraga', 'bulutangkis', ' '], trim($s));

        return array_values(array_unique(preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * Kolom ekskul master (indeks) untuk satu ekskul: pilihan koordinator (leger_name) dulu, lalu namanya sendiri.
     * Cocok bila sama setelah diseragamkan, atau bila satu nama memuat seluruh kata nama lain dan hanya ada satu kandidat
     * ("Futsal" → "FUTSAL & SEPAK BOLA"). Selain itu null: tidak ditebak.
     *
     * @param  list<string>  $columns
     */
    public function extraColumn(array $columns, \App\Models\Extracurricular $e): ?int
    {
        $words = array_map(fn ($c) => $this->extraWords($c), $columns);
        foreach (array_filter([(string) $e->leger_name, (string) $e->name]) as $name) {
            $w = $this->extraWords($name);
            if (! $w) {
                continue;
            }
            foreach ($words as $j => $x) {
                if (implode('', $x) === implode('', $w)) {
                    return $j;
                }
            }
            $hits = array_keys(array_filter($words, fn ($x) => $x && (! array_diff($w, $x) || ! array_diff($x, $w))));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /** Semua nama ekskul di master leger sekolah (gabungan tiap tingkat), untuk pilihan nama ekskul. */
    public function extraNames(School $school): array
    {
        $out = [];
        foreach ($school->grades() ?: [null] as $g) {
            foreach ($this->structureForGrade($school, $g)['extracurriculars'] as $n) {
                $out[implode('', $this->extraWords($n))] ??= $n;
            }
        }

        return array_values($out);
    }

    /**
     * Predikat terkirim per siswa per kolom master. Dua ekskul ke satu kolom → predikat terbaik.
     *
     * @return array<int, array<int, string>>
     */
    private function sentExtras(School $school, array $columns, Collection $studentIds): array
    {
        $out = [];
        foreach (app(ExtracurricularService::class)->sentGrades($studentIds, $school->currentAcademicYear(), $school->currentSemester()) as $sid => $list) {
            foreach ($list as $x) {
                if (($j = $this->extraColumn($columns, $x['ekskul'])) !== null) {
                    $out[$sid][$j] = isset($out[$sid][$j]) ? min($out[$sid][$j], $x['grade']) : $x['grade'];
                }
            }
        }

        return $out;
    }

    /** Kolom master yang diisi koordinator (ekskul aktif yang punya guru koordinator); wali kelas tidak mengisinya. */
    private function linkedExtras(array $columns): array
    {
        return \App\Models\Extracurricular::query()->where('status', 'aktif')->whereNotNull('teacher_id')->get(['id', 'name', 'leger_name'])
            ->map(fn ($e) => $this->extraColumn($columns, $e))->filter(fn ($j) => $j !== null)->unique()->sort()->values()->all();
    }

    /** Kelompok mapel berurutan untuk rapor: [[label, [indeks mapel...]], ...]. */
    public function groups(array $st): array
    {
        $out = [];
        foreach ($st['subjects'] as $j => $sub) {
            $g = $sub['group'] ?: 'Mata Pelajaran Umum';
            $out[$g][] = $j;
        }

        return array_map(fn ($label, $idx) => ['label' => $label, 'subjects' => $idx], array_keys($out), array_values($out));
    }

    /**
     * Kalimat capaian kompetensi di rapor.
     * predikat : "Mencapai kompetensi dengan sangat baik/baik/cukup baik.../Belum mencapai kompetensi dalam hal {capaian} {perlu peningkatan}".
     * per siswa: "{nama} menunjukkan pemahaman dalam ..." / "{nama} membutuhkan bimbingan dalam ...".
     *
     * @return list<string>
     */
    public function describe(string $mode, string $name, ?float $score, array $comp): array
    {
        [$m, $n] = [trim((string) ($comp[0] ?? '')), trim((string) ($comp[1] ?? ''))];
        if ($mode === self::MODE_PREDICATE) {
            if ($score === null) {
                return [];
            }
            $lead = match (true) {
                $score >= 90 => 'Mencapai kompetensi dengan sangat baik',
                $score >= 80 => 'Mencapai kompetensi dengan baik',
                $score >= 70 => 'Mencapai kompetensi dengan cukup baik dan perlu ditingkatkan lagi',
                default => 'Belum mencapai kompetensi',
            };
            $what = trim($m.($m !== '' && $n !== '' ? ' ' : '').$n);

            return [$what === '' ? $lead.'.' : $lead.' dalam hal '.$what];
        }

        return array_values(array_filter([
            $m !== '' ? $name.' menunjukkan pemahaman dalam '.$m : null,
            $n !== '' ? $name.' membutuhkan bimbingan dalam '.$n : null,
        ]));
    }

    /**
     * Keterangan ekstrakurikuler: A/B/C/D → kalimat seperti master; teks lain apa adanya; kosong/"-" → tidak ikut.
     *
     * @return array{name:string,text:string}|null
     */
    public function extraText(string $name, string $value): ?array
    {
        $v = trim($value);
        if ($v === '' || $v === '-') {
            return null;
        }
        $desc = match (strtoupper($v)) {
            'A' => 'Melaksanakan '.$name.' dengan sangat baik',
            'B' => 'Melaksanakan '.$name.' dengan baik',
            'C' => 'Melaksanakan '.$name.' dengan cukup baik',
            'D' => 'Melaksanakan '.$name.' dengan kurang baik',
            default => $v,
        };

        return ['name' => $name, 'text' => $desc];
    }

    /** Indeks mapel pengurai seri: Bahasa Indonesia, Matematika, Bahasa Inggris (bila ada). */
    private function tieIndexes(array $subjects): array
    {
        $out = [];
        foreach ($subjects as $i => $s) {
            $n = mb_strtolower($s['name']);
            if (str_contains($n, 'bahasa indonesia') || str_contains($n, 'matematika') || str_contains($n, 'bahasa inggris')) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /** @param list<int> $locked kolom mapel yang bersumber dari Daftar Nilai: nilainya tidak diubah dari ketikan wali. */
    public function saveEntry(School $school, Classroom $c, Student $s, array $d, int $by, array $locked = []): void
    {
        abort_unless($s->classroom_id === $c->id, 404);
        $st = $this->structure($school, $c);
        $e = LegerEntry::query()->firstOrNew(['student_id' => $s->id, 'term' => $this->term($school)], ['classroom_id' => $c->id]);
        $e->classroom_id = $c->id;

        if (array_key_exists('scores', $d)) {
            $e->scores = array_map(function ($v) {
                if ($v === null || $v === '') {
                    return null;
                }
                $n = (float) str_replace(',', '.', (string) $v);
                if (! is_numeric(str_replace(',', '.', (string) $v)) || $n < 0 || $n > 100) {
                    throw ValidationException::withMessages(['scores' => 'Nilai harus 0 sampai 100.']);
                }

                return $n;
            }, array_slice(array_pad((array) $d['scores'], count($st['subjects']), null), 0, count($st['subjects'])));
            $old = (array) ($e->getOriginal('scores') ?? []);
            if (is_string($e->getOriginal('scores'))) {
                $old = (array) json_decode($e->getOriginal('scores'), true);
            }
            $scores = $e->scores;
            foreach ($locked as $j) {
                $scores[$j] = isset($old[$j]) && $old[$j] !== '' ? (float) $old[$j] : null;
            }
            $e->scores = $scores;
        }
        if (array_key_exists('competencies', $d)) {
            $e->competencies = array_map(fn ($p) => [mb_substr((string) ($p[0] ?? ''), 0, 1000), mb_substr((string) ($p[1] ?? ''), 0, 1000)],
                array_slice(array_pad((array) $d['competencies'], count($st['subjects']), ['', '']), 0, count($st['subjects'])));
        }
        if (array_key_exists('extras', $d)) {
            $e->extras = array_map(fn ($v) => mb_substr(trim((string) $v), 0, 20), array_slice(array_pad((array) $d['extras'], count($st['extracurriculars']), ''), 0, count($st['extracurriculars'])));
            // Nilai dari koordinator tidak disalin ke isian wali; di kolom milik koordinator wali hanya bisa menghapus isian lamanya.
            $sent = $this->sentExtras($school, $st['extracurriculars'], collect([$s->id]))[$s->id] ?? [];
            $linked = $this->linkedExtras($st['extracurriculars']);
            $was = (array) (LegerEntry::query()->whereKey($e->id)->first()?->extras ?? []);
            $e->extras = array_map(fn ($v, $j) => isset($sent[$j]) ? '' : (in_array($j, $linked, true) && $v !== '' ? (string) ($was[$j] ?? '') : $v), $e->extras, array_keys($e->extras));
        }
        if (array_key_exists('absences', $d)) {
            // null / kosong = ikut rekap absensi.
            $abs = array_map(function ($v) {
                if ($v === null || trim((string) $v) === '') {
                    return null;
                }
                if (! preg_match('/^\d{1,3}$/', trim((string) $v)) || (int) $v > 366) {
                    throw ValidationException::withMessages(['absences' => 'Isi angka hari 0 sampai 366.']);
                }

                return (int) $v;
            }, array_slice(array_pad(array_values((array) $d['absences']), 3, null), 0, 3));
            $e->absences = array_filter($abs, fn ($v) => $v !== null) ? $abs : null;
        }
        if (array_key_exists('co_curricular', $d)) {
            // Nilai angka 0–100 (format baru); predikat teks lama (Sangat Baik/Baik/Cukup/Perlu Bimbingan) tetap diterima.
            $v = str_replace(',', '.', trim((string) $d['co_curricular']));
            if ($v !== '' && ! (is_numeric($v) && (float) $v >= 0 && (float) $v <= 100) && ! in_array(mb_strtolower($v), array_map('mb_strtolower', self::CO_PREDICATES), true)) {
                throw ValidationException::withMessages(['co_curricular' => 'Nilai kokurikuler harus angka 0 sampai 100.']);
            }
            $e->co_curricular = $v === '' ? null : (is_numeric($v) ? (string) round((float) $v, 2) : mb_substr($v, 0, 60));
        }
        if (array_key_exists('note', $d)) {
            $e->homeroom_note = mb_substr(trim((string) $d['note']), 0, 1000) ?: null;
        }
        if (array_key_exists('promotion', $d)) {
            $e->promotion = $d['promotion'] === 'tinggal' ? 'tinggal' : null; // null = naik (bawaan)
        }
        $e->updated_by = $by;
        $e->save();
    }

    /** "Terapkan teks siswa pertama ke semua" untuk satu mapel. */
    public function applyCompetency(School $school, Classroom $c, int $subject, int $by): int
    {
        $sheet = $this->sheet($school, $c);
        $first = $sheet['rows'][0]['competencies'][$subject] ?? null;
        abort_if($first === null, 422, 'Kelas belum punya siswa atau mapel tidak ada.');
        foreach ($sheet['rows'] as $r) {
            $comp = $r['competencies'];
            $comp[$subject] = $first;
            $this->saveEntry($school, $c, Student::findOrFail($r['student']['id']), ['competencies' => $comp], $by);
        }

        return count($sheet['rows']);
    }

    public const CO_PREDICATES = ['Sangat Baik', 'Baik', 'Cukup', 'Perlu Bimbingan'];

    /** Predikat kokurikuler dari nilai (≥90 Sangat Baik, ≥80 Baik, ≥70 Cukup, lainnya Perlu Bimbingan) atau teks predikat lama. */
    public function coPredicate(string $co): string
    {
        if ($co === '') {
            return '';
        }
        if (! is_numeric($co)) {
            return $co;
        }
        $n = (float) $co;

        return $n >= 90 ? 'Sangat Baik' : ($n >= 80 ? 'Baik' : ($n >= 70 ? 'Cukup' : 'Perlu Bimbingan'));
    }

    /** Deskripsi kokurikuler di rapor, otomatis dari nilai/predikat. */
    public function coText(string $name, string $co): string
    {
        $p = $this->coPredicate($co);
        if ($p === '') {
            return '';
        }
        $cap = match (mb_strtolower($p)) {
            'sangat baik' => 'sangat baik', 'cukup' => 'cukup baik', 'perlu bimbingan' => 'yang masih perlu bimbingan', default => 'baik',
        };
        $cap = str_starts_with($cap, 'yang ') ? 'capaian '.$cap : 'capaian yang '.$cap;

        return $name.' pada semester ini menunjukkan '.$cap.' dalam penguatan profil lulusan, yang ditunjukkan melalui kegiatan kokurikuler dengan predikat '.$p.'.';
    }

    /**
     * Kotak Keputusan di rapor semester genap: ['from' => 'X', 'to' => 'XI', 'final' => false].
     * Tingkat akhir (XII/9/6): ['from' => 'XII', 'to' => null, 'final' => true] → Lulus / Tidak Lulus.
     * null bila semester gasal atau tingkat tidak dikenali.
     */
    public function promotion(School $school, Classroom $c): ?array
    {
        if ($school->currentSemester() !== 'Genap') {
            return null;
        }
        $level = $school->schoolLevel();
        $g = (string) ($c->grade ?: \App\Support\SchoolLevel::gradeOf((string) $c->name, $level));
        if ($g === '' || ! in_array($g, \App\Support\SchoolLevel::grades($level), true)) {
            return null;
        }
        $next = \App\Support\SchoolLevel::nextGrade($g, $level);

        return ['from' => $g, 'to' => $next, 'final' => $next === null];
    }

    public function phase(Classroom $c): string
    {
        $g = strtoupper(strtok(trim($c->grade ?: $c->name), ' -'));

        return in_array($g, ['X', '10'], true) ? 'E' : 'F';
    }

    public function classesForAdmin(School $school): Collection
    {
        $term = $this->term($school);
        $dist = LegerDistribution::query()->where('term', $term)->get()->keyBy('classroom_id');

        return Classroom::query()->with('homeroomTeacher:id,name')->withCount(['students' => fn ($q) => $q->where('is_active', true)])->orderBy('name')->get()
            ->sortBy(fn (Classroom $c) => [array_search((string) $c->grade, $school->grades(), true) === false ? 99 : array_search((string) $c->grade, $school->grades(), true), $c->name])->values()
            ->map(function (Classroom $c) use ($dist) {
                $d = $dist->get($c->id);
                $state = ! $c->homeroom_teacher_id ? 'no_homeroom' : (! $d ? 'pending' : ($d->teacher_id === $c->homeroom_teacher_id ? 'distributed' : 'redistribute'));

                return ['id' => $c->id, 'name' => $c->name, 'grade' => $c->grade, 'students' => $c->students_count, 'homeroom' => $c->homeroomTeacher?->only(['id', 'name']),
                    'state' => $state, 'distributed_at' => $d?->distributed_at?->toIso8601String()];
            });
    }
}
