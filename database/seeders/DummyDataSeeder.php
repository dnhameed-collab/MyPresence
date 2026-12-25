<?php

namespace Database\Seeders;

use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data dummy untuk uji tampilan LOKAL (sekolah demo + panel pusat).
 * Jalankan: php artisan db:seed --class=DummyDataSeeder
 * Aman dijalankan ulang: data dummy sebelumnya dihapus dulu. Ditolak di production.
 */
class DummyDataSeeder extends Seeder
{
    private const YEAR = '2026/2027';

    private const TERM = 'Gasal 2026/2027';

    private const PER_CLASS = 28;

    private int $sid;

    private CarbonImmutable $now;

    private array $days = [];          // tanggal sekolah (Y-m-d), lama → baru

    private array $classStudents = []; // classroom_id => [student_id...]

    private array $studentUser = [];   // student_id => user_id

    private array $teacherUser = [];   // teacher_id => user_id

    private array $att = [];           // "date|student_id" => status

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('DummyDataSeeder ditolak di production.');

            return;
        }
        mt_srand(20261222);
        $school = School::query()->where('subdomain', 'demo')->firstOrFail();
        $this->sid = $school->id;
        $this->now = CarbonImmutable::now('Asia/Jakarta');
        for ($d = $this->now->subWeeks(6)->startOfDay(); $d->lte($this->now); $d = $d->addDay()) {
            if ($d->isWeekday()) {
                $this->days[] = $d->toDateString();
            }
        }

        DB::transaction(function () use ($school) {
            $this->wipe();
            $this->renameTeachersAndSubjects();
            $this->students($school);
            $this->attendance();
            $this->teacherAttendance();
            $this->journalsAndEntries();
            $this->announcements();
            $this->assignments();
            $this->extracurriculars();
            $this->gradeBooks();
            $this->cbt();
            $this->homeroom();
            $this->boardAndLibrary();
            $this->notifications();
            $this->central();
        });

        $this->command?->info('Data dummy selesai: '.DB::table('students')->where('school_id', $this->sid)->count().' siswa, '
            .DB::table('attendances')->where('school_id', $this->sid)->count().' presensi.');
    }

    // ── Bersih-bersih data dummy lama ─────────────────────────────────
    private function wipe(): void
    {
        $tenant = ['attendances', 'teacher_attendances', 'teacher_class_entries', 'journals', 'announcements', 'assignment_done', 'assignments',
            'extracurricular_attendances', 'extracurricular_sessions', 'extracurricular_members', 'extracurriculars', 'grade_entries', 'grade_books',
            'cbt_answers', 'cbt_attempts', 'cbt_exam_questions', 'cbt_exam_classes', 'cbt_exams', 'cbt_questions', 'cbt_banks',
            'class_cash_entries', 'class_cash_settings', 'class_notes', 'duty_rosters', 'agenda_pages', 'library_items', 'user_notifications'];
        foreach ($tenant as $t) {
            DB::table($t)->where('school_id', $this->sid)->delete();
        }
        $dummy = DB::table('students')->where('school_id', $this->sid)->where('nis', '>=', '240000')->pluck('user_id', 'id');
        DB::table('student_enrollments')->whereIn('student_id', $dummy->keys())->delete();
        DB::table('students')->whereIn('id', $dummy->keys())->delete();
        DB::table('users')->whereIn('id', $dummy->values())->delete();

        $schools = DB::table('schools')->where('subdomain', 'like', 'dummy-%')->pluck('id');
        DB::table('invoice_payments')->whereIn('invoice_id', DB::table('invoices')->pluck('id'))->delete();
        DB::table('bank_mutations')->delete();
        DB::table('invoices')->delete();
        DB::table('schools')->whereIn('id', $schools)->delete();
        DB::table('payroll_items')->delete();
        DB::table('payroll_runs')->delete();
        DB::table('employees')->delete();
        DB::table('cash_entries')->delete();
    }

    // ── Guru & mapel realistis ────────────────────────────────────────
    private function renameTeachersAndSubjects(): void
    {
        $map = [];
        foreach (self::SUBJECTS as $i => $name) {
            $map['Mata Pelajaran '.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)] = $name;
        }
        foreach ($map as $old => $new) {
            DB::table('schedules')->where('school_id', $this->sid)->where('subject', $old)->update(['subject' => $new]);
        }
        $teachers = DB::table('teachers')->where('school_id', $this->sid)->orderBy('id')->get();
        foreach ($teachers as $i => $t) {
            $this->teacherUser[$t->id] = $t->user_id;
            $name = self::TEACHERS[$i % count(self::TEACHERS)];
            $main = DB::table('schedules')->where('teacher_id', $t->id)->select('subject', DB::raw('COUNT(*) n'))
                ->groupBy('subject')->orderByDesc('n')->value('subject');
            $subject = $main ?? ($map[$t->subject] ?? $t->subject);
            DB::table('teachers')->where('id', $t->id)->update(['name' => $name, 'subject' => $subject,
                'position' => $i === 0 ? 'Wali Kelas X-FKK 1' : ($i < 4 ? ['Wakasek Kurikulum', 'Wakasek Kesiswaan', 'Kepala Program Keahlian'][$i - 1] : 'Guru Mapel')]);
            DB::table('users')->where('id', $t->user_id)->update(['name' => $name]);
        }
        // Wali kelas untuk tiap rombel
        foreach (DB::table('classrooms')->where('school_id', $this->sid)->orderBy('id')->pluck('id') as $i => $cid) {
            DB::table('classrooms')->where('id', $cid)->update(['homeroom_teacher_id' => $teachers[$i % $teachers->count()]->id]);
        }
        DB::table('users')->where('school_id', $this->sid)->where('role', 'admin')->update(['name' => 'Rina Kartika (Operator)']);
    }

    // ── Siswa: 28 per rombel ─────────────────────────────────────────
    private function students(School $school): void
    {
        $hash = password_hash('siswa123', PASSWORD_BCRYPT, ['cost' => 4]);
        $classes = DB::table('classrooms')->where('school_id', $this->sid)->orderBy('id')->get();
        $seq = ['X' => 0, 'XI' => 0, 'XII' => 0];
        $roles = ['ketua', 'wakil', 'sekretaris_1', 'bendahara_1'];
        $t = now();
        foreach ($classes as $c) {
            $existing = DB::table('students')->where('classroom_id', $c->id)->pluck('id')->all();
            $need = self::PER_CLASS - count($existing);
            $born = ['X' => 2010, 'XI' => 2009, 'XII' => 2008][$c->grade] ?? 2009;
            for ($k = 0; $k < $need; $k++) {
                $g = mt_rand(0, 1) ? 'L' : 'P';
                $name = $this->personName($g);
                $nis = ['X' => '26', 'XI' => '25', 'XII' => '24'][$c->grade].str_pad((string) ++$seq[$c->grade], 4, '0', STR_PAD_LEFT);
                $birth = sprintf('%d-%02d-%02d', $born, mt_rand(1, 12), mt_rand(1, 28));
                $uid = DB::table('users')->insertGetId(['school_id' => $this->sid, 'role' => 'student', 'username' => $nis, 'name' => $name,
                    'password' => $hash, 'must_change_password' => 0, 'is_active' => 1, 'created_at' => $t, 'updated_at' => $t]);
                $sid = DB::table('students')->insertGetId(['school_id' => $this->sid, 'user_id' => $uid, 'classroom_id' => $c->id, 'nis' => $nis,
                    'nisn' => '00'.mt_rand(10000000, 99999999), 'name' => $name, 'gender' => $g, 'birth_date' => $birth,
                    'class_role' => $roles[$k] ?? null, 'is_active' => 1, 'status' => 'aktif', 'created_at' => $t, 'updated_at' => $t]);
                DB::table('student_enrollments')->insert(['school_id' => $this->sid, 'student_id' => $sid, 'academic_year' => self::YEAR,
                    'classroom_id' => $c->id, 'classroom_name' => $c->name, 'grade' => $c->grade, 'status' => 'aktif', 'created_at' => $t, 'updated_at' => $t]);
            }
        }
        foreach (DB::table('students')->where('school_id', $this->sid)->where('is_active', 1)->get(['id', 'classroom_id', 'user_id']) as $s) {
            $this->classStudents[$s->classroom_id][] = $s->id;
            $this->studentUser[$s->id] = $s->user_id;
        }
        DB::table('schools')->where('id', $this->sid)->update(['student_quota' => 1500, 'name' => 'SMK Bina Husada Mandiri',
            'npsn' => '20341987', 'level' => 'sma', 'address' => 'Jl. Pendidikan No. 17, Kota Bandung, Jawa Barat',
            'contact_name' => 'Drs. H. Ahmad Fauzi, M.Pd.', 'contact_phone' => '081234567890']);
    }

    // ── Presensi siswa ────────────────────────────────────────────────
    private function attendance(): void
    {
        $rows = [];
        foreach ($this->days as $date) {
            foreach ($this->classStudents as $cid => $ids) {
                foreach ($ids as $sid) {
                    $r = mt_rand(1, 1000);
                    $st = $r <= 925 ? 'H' : ($r <= 955 ? 'S' : ($r <= 980 ? 'I' : 'A'));
                    $this->att["$date|$sid"] = $st;
                    $late = $st === 'H' && mt_rand(1, 100) <= 7;
                    $at = $st === 'H' ? CarbonImmutable::parse("$date 06:35", 'Asia/Jakarta')->addMinutes($late ? mt_rand(81, 110) : mt_rand(0, 75))->utc() : null;
                    $rows[] = ['school_id' => $this->sid, 'student_id' => $sid, 'classroom_id' => $cid, 'date' => $date, 'status' => $st,
                        'method' => $st === 'H' ? 'qr' : ($st === 'A' ? 'auto' : 'manual'), 'scanned_at' => $at, 'is_late' => $late ? 1 : 0,
                        'note' => $st === 'S' ? 'Surat dokter' : ($st === 'I' ? 'Acara keluarga' : null),
                        'created_at' => $at ?? "$date 01:30:00", 'updated_at' => $at ?? "$date 01:30:00"];
                    if (count($rows) >= 2000) {
                        DB::table('attendances')->insert($rows);
                        $rows = [];
                    }
                }
            }
        }
        DB::table('attendances')->insert($rows);
    }

    private function teacherAttendance(): void
    {
        $rows = [];
        foreach ($this->days as $date) {
            foreach ($this->teacherUser as $tid => $uid) {
                if (mt_rand(1, 100) > 95) {
                    continue;
                }
                $at = CarbonImmutable::parse("$date 06:20", 'Asia/Jakarta')->addMinutes(mt_rand(0, 100) < 90 ? mt_rand(0, 85) : mt_rand(96, 120))->utc();
                $rows[] = ['school_id' => $this->sid, 'teacher_id' => $tid, 'date' => $date, 'checked_in_at' => $at, 'method' => mt_rand(1, 20) === 1 ? 'manual' : 'qr',
                    'created_at' => $at, 'updated_at' => $at];
            }
        }
        foreach (array_chunk($rows, 1000) as $c) {
            DB::table('teacher_attendances')->insert($c);
        }
    }

    // ── Jurnal mengajar & presensi masuk kelas (3 minggu terakhir) ─────
    private function journalsAndEntries(): void
    {
        $periods = DB::table('lesson_periods')->where('school_id', $this->sid)->where('is_break', 0)->orderBy('sort')->get()->values();
        $start = fn (int $p) => $periods[$p - 1]->starts_at ?? '07:55:00';
        $schedules = DB::table('schedules')->where('school_id', $this->sid)->get()->groupBy('day');
        $jr = $en = [];
        $topicIdx = [];
        foreach (array_slice($this->days, -15) as $date) {
            $dow = CarbonImmutable::parse($date)->dayOfWeekIso;
            foreach ($schedules[$dow] ?? [] as $s) {
                if (! $s->teacher_id || ! isset($this->classStudents[$s->classroom_id])) {
                    continue;
                }
                $pe = $s->period_start + $s->period_count - 1;
                $late = mt_rand(1, 100) <= 8;
                $at = CarbonImmutable::parse("$date ".$start($s->period_start), 'Asia/Jakarta')->addMinutes($late ? mt_rand(11, 20) : mt_rand(-3, 6))->utc();
                if (mt_rand(1, 100) <= 93) {
                    $en[] = ['school_id' => $this->sid, 'teacher_id' => $s->teacher_id, 'schedule_id' => $s->id, 'classroom_id' => $s->classroom_id,
                        'subject' => $s->subject, 'period_start' => $s->period_start, 'period_end' => $pe, 'date' => $date, 'entered_at' => $at,
                        'is_late' => $late ? 1 : 0, 'method' => 'qr', 'created_at' => $at, 'updated_at' => $at];
                }
                if (mt_rand(1, 100) <= 88) {
                    $c = ['H' => 0, 'S' => 0, 'I' => 0, 'A' => 0];
                    foreach ($this->classStudents[$s->classroom_id] as $sid) {
                        $c[$this->att["$date|$sid"] ?? 'H']++;
                    }
                    $key = $s->classroom_id.'|'.$s->subject;
                    $n = $topicIdx[$key] = ($topicIdx[$key] ?? mt_rand(6, 9)) + 1;
                    $jr[] = ['school_id' => $this->sid, 'teacher_id' => $s->teacher_id, 'classroom_id' => $s->classroom_id, 'date' => $date,
                        'period_start' => $s->period_start, 'period_end' => $pe, 'subject' => $s->subject,
                        'topic' => self::TOPICS[($n + strlen($s->subject)) % count(self::TOPICS)].' (pertemuan ke-'.$n.')',
                        'notes' => self::JOURNAL_NOTES[mt_rand(0, count(self::JOURNAL_NOTES) - 1)],
                        'present' => $c['H'], 'sick' => $c['S'], 'permit' => $c['I'], 'absent' => $c['A'], 'total' => array_sum($c),
                        'created_at' => $at->addMinutes(70), 'updated_at' => $at->addMinutes(70)];
                }
            }
        }
        foreach (array_chunk($en, 1000) as $c) {
            DB::table('teacher_class_entries')->insert($c);
        }
        foreach (array_chunk($jr, 1000) as $c) {
            DB::table('journals')->insert($c);
        }
    }

    // ── Pengumuman ───────────────────────────────────────────────────
    private function announcements(): void
    {
        $admin = DB::table('users')->where('school_id', $this->sid)->where('role', 'admin')->value('id');
        foreach (self::ANNOUNCEMENTS as $i => [$cat, $aud, $title, $body]) {
            $at = $this->now->subDays($i * 2 + mt_rand(0, 1))->setTime(mt_rand(7, 15), mt_rand(0, 59))->utc();
            DB::table('announcements')->insert(['school_id' => $this->sid, 'title' => $title, 'body' => $body, 'audience' => $aud, 'category' => $cat,
                'created_by' => $admin, 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    // ── Tugas & pengumpulan ──────────────────────────────────────────
    private function assignments(): void
    {
        $pairs = DB::table('schedules')->where('school_id', $this->sid)->whereNotNull('teacher_id')
            ->select('teacher_id', 'classroom_id', 'subject')->distinct()->get();
        // Pastikan kelas X-FKK 1 (siswa demo 1001) & guru demo mendapat tugas
        $pick = $pairs->filter(fn ($p) => $p->classroom_id == 1 || $p->teacher_id == 1)
            ->merge($pairs->shuffle()->take(70))->unique(fn ($p) => "$p->teacher_id|$p->classroom_id|$p->subject");
        foreach ($pick as $p) {
            foreach (range(1, mt_rand(1, 2)) as $k) {
                $due = $this->now->addDays(mt_rand(-18, 10));
                $created = $due->subDays(mt_rand(5, 9))->setTime(mt_rand(8, 14), 0);
                $created = ($created->gt($this->now->subDay()) ? $this->now->subDays(mt_rand(1, 3))->setTime(mt_rand(8, 14), 0) : $created)->utc();
                $tpl = self::ASSIGNMENTS[mt_rand(0, count(self::ASSIGNMENTS) - 1)];
                $aid = DB::table('assignments')->insertGetId(['school_id' => $this->sid, 'teacher_id' => $p->teacher_id, 'classroom_id' => $p->classroom_id,
                    'subject' => $p->subject, 'title' => $tpl[0].' '.$p->subject, 'description' => $tpl[1], 'due_date' => $due->toDateString(),
                    'due_time' => '23:59:00', 'created_at' => $created, 'updated_at' => $created]);
                $past = $due->lt($this->now);
                $rows = [];
                foreach ($this->classStudents[$p->classroom_id] ?? [] as $sid) {
                    if (mt_rand(1, 100) > ($past ? 88 : 45)) {
                        continue;
                    }
                    $lo = $created->timestamp + 3600;
                    $done = CarbonImmutable::createFromTimestamp(mt_rand($lo, max($lo, min($due->endOfDay()->timestamp, $this->now->timestamp))));
                    $graded = $past && mt_rand(1, 100) <= 75;
                    $rows[] = ['school_id' => $this->sid, 'assignment_id' => $aid, 'student_id' => $sid, 'done_at' => $done->utc(),
                        'score' => $graded ? mt_rand(68, 98) : null, 'feedback' => $graded && mt_rand(0, 2) === 0 ? 'Bagus, pertahankan!' : null,
                        'graded_by' => $graded ? $this->teacherUser[$p->teacher_id] ?? null : null, 'graded_at' => $graded ? $due->addDay()->utc() : null];
                }
                DB::table('assignment_done')->insert($rows);
            }
        }
    }

    // ── Ekstrakurikuler ──────────────────────────────────────────────
    private function extracurriculars(): void
    {
        $all = array_merge(...array_values($this->classStudents));
        $t = now();
        foreach (self::EKSKUL as $i => [$code, $name, $cat, $day, $place]) {
            $tid = $i + 2;
            $eid = DB::table('extracurriculars')->insertGetId(['school_id' => $this->sid, 'code' => $code, 'name' => $name, 'leger_name' => $name,
                'category' => $cat, 'day' => $day, 'starts_at' => '14:45', 'ends_at' => '16:30', 'location' => $place, 'quota' => 40,
                'teacher_id' => $tid, 'teacher_assigned_at' => '2026-07-20', 'status' => 'aktif', 'require_wifi' => 0, 'qr_secret' => Str::random(40),
                'created_at' => $t, 'updated_at' => $t]);
            $members = array_slice($this->shuffled($all), 0, mt_rand(18, 32));
            if ($i < 2) {
                $members = array_values(array_unique(array_merge([1, 2, 3], $members)));
            }
            $roleKeys = ['koordinator', 'wakil', 'sekretaris', 'bendahara'];
            foreach ($members as $k => $sid) {
                DB::table('extracurricular_members')->insert(['school_id' => $this->sid, 'extracurricular_id' => $eid, 'student_id' => $sid,
                    'academic_year' => self::YEAR, 'status' => 'aktif', 'requested_at' => '2026-07-22 02:00:00', 'decided_by' => $this->teacherUser[$tid] ?? null,
                    'decided_at' => '2026-07-24 03:00:00', 'role' => $roleKeys[$k] ?? null, 'role_assigned_at' => isset($roleKeys[$k]) ? '2026-08-01' : null,
                    'can_record' => $k === 0 ? 1 : 0, 'created_at' => $t, 'updated_at' => $t]);
            }
            // pending
            foreach (array_slice($this->shuffled($all), 0, 3) as $sid) {
                if (! in_array($sid, $members, true)) {
                    DB::table('extracurricular_members')->insert(['school_id' => $this->sid, 'extracurricular_id' => $eid, 'student_id' => $sid,
                        'academic_year' => self::YEAR, 'status' => 'menunggu', 'requested_at' => $this->now->subDays(2)->utc(), 'created_at' => $t, 'updated_at' => $t]);
                }
            }
            $dates = array_values(array_filter($this->days, fn ($d) => CarbonImmutable::parse($d)->dayOfWeekIso === $day));
            foreach ($dates as $n => $date) {
                $last = $n === count($dates) - 1;
                $ses = DB::table('extracurricular_sessions')->insertGetId(['school_id' => $this->sid, 'extracurricular_id' => $eid, 'academic_year' => self::YEAR,
                    'semester' => 'Gasal', 'date' => $date, 'number' => $n + 10, 'starts_at' => '14:45', 'ends_at' => '16:30', 'place' => $place,
                    'topic' => self::EKSKUL_TOPICS[($n + $i) % count(self::EKSKUL_TOPICS)], 'objective' => 'Meningkatkan keterampilan dan kekompakan anggota.',
                    'activity' => 'Pemanasan, materi inti, praktik berkelompok, evaluasi.', 'result' => 'Kegiatan berjalan lancar.',
                    'status' => $last ? 'selesai' : 'tervalidasi', 'opened_by' => $this->teacherUser[$tid] ?? null,
                    'closed_at' => "$date 09:30:00", 'validated_by' => $last ? null : ($this->teacherUser[$tid] ?? null), 'validated_at' => $last ? null : "$date 10:00:00",
                    'created_at' => "$date 07:45:00", 'updated_at' => "$date 09:30:00"]);
                $rows = [];
                foreach ($members as $sid) {
                    $r = mt_rand(1, 100);
                    $st = $r <= 85 ? 'H' : ($r <= 91 ? 'I' : ($r <= 95 ? 'S' : 'A'));
                    $rows[] = ['school_id' => $this->sid, 'extracurricular_session_id' => $ses, 'student_id' => $sid, 'status' => $st,
                        'method' => $st === 'H' ? 'qr' : 'manual', 'checked_in_at' => $st === 'H' ? "$date 07:4".mt_rand(5, 9).':00' : null,
                        'created_at' => "$date 07:50:00", 'updated_at' => "$date 07:50:00"];
                }
                DB::table('extracurricular_attendances')->insert($rows);
            }
        }
    }

    // ── Buku nilai (Gasal) ───────────────────────────────────────────
    private function gradeBooks(): void
    {
        $pairs = DB::table('schedules')->where('school_id', $this->sid)->whereNotNull('teacher_id')
            ->where(fn ($q) => $q->where('teacher_id', 1)->orWhereIn('classroom_id', [1, 2, 22]))
            ->select('teacher_id', 'classroom_id', 'subject')->distinct()->get();
        $grades = DB::table('classrooms')->where('school_id', $this->sid)->pluck('grade', 'id');
        $t = now();
        foreach ($pairs as $p) {
            $n = 4;
            $bid = DB::table('grade_books')->insertGetId(['school_id' => $this->sid, 'teacher_id' => $p->teacher_id, 'classroom_id' => $p->classroom_id,
                'subject' => $p->subject, 'term' => self::TERM, 'phase' => ($grades[$p->classroom_id] ?? 'X') === 'X' ? 'E' : 'F', 'lm_count' => $n,
                'lm_labels' => json_encode(['LM 1', 'LM 2', 'LM 3', 'LM 4']), 'created_at' => $t, 'updated_at' => $t]);
            $rows = [];
            foreach ($this->classStudents[$p->classroom_id] ?? [] as $sid) {
                $base = mt_rand(70, 92);
                $lm = array_pad(array_map(fn () => min(100, max(55, $base + mt_rand(-8, 8))), range(1, $n)), 10, null);
                $rows[] = ['school_id' => $this->sid, 'grade_book_id' => $bid, 'student_id' => $sid, 'lm' => json_encode($lm),
                    'sts_nontes' => min(100, $base + mt_rand(-5, 6)), 'sts_tes' => min(100, $base + mt_rand(-10, 6)),
                    'sas_nontes' => null, 'sas_tes' => null, 'updated_by' => $this->teacherUser[$p->teacher_id] ?? null, 'created_at' => $t, 'updated_at' => $t];
            }
            DB::table('grade_entries')->insert($rows);
        }
    }

    // ── CBT: paket soal, ujian selesai & ujian mendatang ─────────────
    private function cbt(): void
    {
        $t = now();
        $tid = 1;
        $tuser = $this->teacherUser[$tid] ?? null;
        $subject = DB::table('teachers')->where('id', $tid)->value('subject');
        $bank = DB::table('cbt_banks')->insertGetId(['school_id' => $this->sid, 'teacher_id' => $tid, 'kind' => 'pas', 'name' => 'Paket SAS '.$subject,
            'subject' => $subject, 'grade' => 'X', 'status' => 'diterima', 'reviewed_by' => 2, 'reviewed_at' => $this->now->subDays(20)->utc(),
            'submitted_at' => $this->now->subDays(22)->utc(), 'question_count' => count(self::CBT_QUESTIONS), 'created_by' => $tuser,
            'creator_name' => DB::table('teachers')->where('id', $tid)->value('name'), 'created_at' => $t, 'updated_at' => $t]);
        DB::table('cbt_banks')->insert(['school_id' => $this->sid, 'teacher_id' => $tid, 'kind' => 'uh', 'name' => 'Ulangan Harian Bab 3',
            'subject' => $subject, 'grade' => 'X', 'status' => 'draf', 'question_count' => 0, 'created_by' => $tuser,
            'creator_name' => DB::table('teachers')->where('id', $tid)->value('name'), 'created_at' => $t, 'updated_at' => $t]);
        foreach (self::CBT_QUESTIONS as $i => [$body, $opts, $ans]) {
            DB::table('cbt_questions')->insert(['school_id' => $this->sid, 'cbt_bank_id' => $bank, 'number' => $i + 1, 'type' => 'pg', 'body' => $body,
                'options' => json_encode(array_map(fn ($o) => ['text' => $o, 'image' => null], $opts)), 'answer' => $ans, 'score' => 10]);
        }
        $exams = [
            ['Sumatif Akhir Semester '.$subject, 'pas', 'SAS-X-'.mt_rand(1000, 9999), $this->now->subDays(5)->setTime(7, 30), true],
            ['Ulangan Harian '.$subject, 'uh', 'UH-X-'.mt_rand(1000, 9999), $this->now->addDay()->setTime(9, 0), false],
        ];
        foreach ($exams as [$title, $kind, $code, $start, $done]) {
            $eid = DB::table('cbt_exams')->insertGetId(['school_id' => $this->sid, 'title' => $title, 'kind' => $kind, 'teacher_id' => $tid, 'subject' => $subject,
                'grade' => 'X', 'code' => $code, 'starts_at' => $start->utc(), 'ends_at' => $start->addHours(3)->utc(), 'duration_minutes' => 60,
                'shuffle_questions' => 1, 'shuffle_options' => 1, 'max_exits' => 3, 'exit_action' => 'catat', 'status' => 'terbit',
                'published_at' => $start->subDays(3)->utc(), 'created_by' => $tuser, 'created_at' => $t, 'updated_at' => $t]);
            $qids = [];
            foreach (self::CBT_QUESTIONS as $i => [$body, $opts, $ans]) {
                $qids[$i] = DB::table('cbt_exam_questions')->insertGetId(['school_id' => $this->sid, 'cbt_exam_id' => $eid, 'number' => $i + 1, 'type' => 'pg',
                    'body' => $body, 'options' => json_encode(array_map(fn ($o) => ['text' => $o, 'image' => null], $opts)), 'answer' => $ans, 'score' => 10]);
            }
            foreach ([1, 2] as $cid) {
                DB::table('cbt_exam_classes')->insert(['school_id' => $this->sid, 'cbt_exam_id' => $eid, 'classroom_id' => $cid, 'essay_grader_id' => $tid]);
                if (! $done) {
                    continue;
                }
                foreach ($this->classStudents[$cid] ?? [] as $sid) {
                    if (($this->att[$start->toDateString()."|$sid"] ?? 'H') !== 'H') {
                        continue;
                    }
                    $skill = mt_rand(45, 100);
                    $order = $this->shuffled(array_values($qids));
                    $optOrders = [];
                    $answers = [];
                    $correct = 0;
                    foreach (self::CBT_QUESTIONS as $i => [$b, $opts, $ans]) {
                        $optOrders[$qids[$i]] = $this->shuffled(array_keys($opts));
                        $ok = mt_rand(1, 100) <= $skill;
                        $choice = $ok ? $ans : ($ans + mt_rand(1, count($opts) - 1)) % count($opts);
                        $correct += $ok ? 1 : 0;
                        $answers[] = [$qids[$i], $choice, $ok];
                    }
                    $n = count(self::CBT_QUESTIONS);
                    $st = $start->addMinutes(mt_rand(0, 10));
                    $aid = DB::table('cbt_attempts')->insertGetId(['school_id' => $this->sid, 'cbt_exam_id' => $eid, 'student_id' => $sid, 'classroom_id' => $cid,
                        'status' => 'selesai', 'started_at' => $st->utc(), 'deadline_at' => $st->addHour()->utc(), 'finished_at' => $st->addMinutes(mt_rand(25, 58))->utc(),
                        'finish_reason' => 'siswa', 'question_order' => json_encode($order), 'option_orders' => json_encode($optOrders),
                        'pg_score' => $correct * 10, 'pg_max' => $n * 10, 'essay_score' => 0, 'essay_max' => 0, 'final_score' => round($correct / $n * 100, 2),
                        'correct' => $correct, 'wrong' => $n - $correct, 'blank' => 0, 'answered' => $n, 'exits' => mt_rand(0, 9) === 0 ? 1 : 0,
                        'created_at' => $st->utc(), 'updated_at' => $st->utc()]);
                    DB::table('cbt_answers')->insert(array_map(fn ($a) => ['school_id' => $this->sid, 'cbt_attempt_id' => $aid, 'cbt_exam_question_id' => $a[0],
                        'choice' => $a[1], 'is_correct' => $a[2] ? 1 : 0, 'score' => $a[2] ? 10 : 0, 'created_at' => $t, 'updated_at' => $t], $answers));
                }
            }
        }
    }

    // ── Wali kelas X-FKK 1: kas, catatan, piket ──────────────────────
    private function homeroom(): void
    {
        $t = now();
        $wali = DB::table('teachers')->where('id', 1)->value('name');
        foreach ([1, 2, 22] as $cid) {
            DB::table('class_cash_settings')->insert(['school_id' => $this->sid, 'classroom_id' => $cid, 'dues_amount' => 5000, 'dues_period' => 'minggu', 'created_at' => $t, 'updated_at' => $t]);
            $ids = $this->classStudents[$cid] ?? [];
            $bendahara = DB::table('students')->where('classroom_id', $cid)->where('class_role', 'bendahara_1')->value('name') ?? $wali;
            $rows = [['school_id' => $this->sid, 'classroom_id' => $cid, 'academic_year' => self::YEAR, 'type' => 'masuk', 'category' => 'saldo_awal', 'amount' => 125000,
                'date' => '2026-07-13', 'description' => 'Saldo awal tahun ajaran', 'student_id' => null, 'recorded_by' => null, 'recorded_name' => $wali, 'created_at' => $t, 'updated_at' => $t]];
            foreach (array_slice($this->days, -20, 20, true) as $k => $date) {
                if (CarbonImmutable::parse($date)->dayOfWeekIso !== 1) {
                    continue;
                }
                foreach ($ids as $sid) {
                    if (mt_rand(1, 100) <= 82) {
                        $rows[] = ['school_id' => $this->sid, 'classroom_id' => $cid, 'academic_year' => self::YEAR, 'type' => 'masuk', 'category' => 'iuran', 'amount' => 5000,
                            'date' => $date, 'description' => 'Iuran mingguan', 'student_id' => $sid, 'recorded_by' => null, 'recorded_name' => $bendahara, 'created_at' => $t, 'updated_at' => $t];
                    }
                }
            }
            foreach ([['kebersihan', 35000, 'Sapu, pel & cairan pembersih'], ['perlengkapan', 48000, 'Spidol & penghapus papan tulis'],
                ['sosial', 100000, 'Jenguk teman sakit'], ['kegiatan', 150000, 'Dekorasi kelas lomba 17-an']] as $k => [$cat, $amt, $desc]) {
                $rows[] = ['school_id' => $this->sid, 'classroom_id' => $cid, 'academic_year' => self::YEAR, 'type' => 'keluar', 'category' => $cat, 'amount' => $amt,
                    'date' => $this->days[count($this->days) - 1 - $k * 6], 'description' => $desc, 'student_id' => null, 'recorded_by' => null, 'recorded_name' => $bendahara, 'created_at' => $t, 'updated_at' => $t];
            }
            DB::table('class_cash_entries')->insert($rows);

            $days = [];
            foreach (array_chunk($ids, (int) ceil(count($ids) / 5)) as $d => $chunk) {
                $days[(string) ($d + 1)] = $chunk;
            }
            DB::table('duty_rosters')->insert(['school_id' => $this->sid, 'classroom_id' => $cid, 'days' => json_encode($days),
                'note' => 'Piket datang 15 menit sebelum bel masuk.', 'created_at' => $t, 'updated_at' => $t]);
            $officers = DB::table('students')->where('classroom_id', $cid)->whereIn('class_role', ['ketua', 'sekretaris_1'])->get(['id', 'name', 'class_role']);
            foreach (self::CLASS_NOTES as $k => $note) {
                $o = $officers[$k % max(1, $officers->count())] ?? null;
                if (! $o) {
                    break;
                }
                DB::table('class_notes')->insert(['school_id' => $this->sid, 'classroom_id' => $cid, 'student_id' => $o->id, 'author_name' => $o->name,
                    'author_role' => \App\Models\Student::CLASS_ROLES[$o->class_role], 'date' => $this->days[count($this->days) - 1 - $k * 3], 'note' => $note, 'created_at' => $t, 'updated_at' => $t]);
            }
        }
    }

    private function boardAndLibrary(): void
    {
        $t = now();
        DB::table('agenda_pages')->insert([
            ['school_id' => $this->sid, 'kind' => 'sekolah', 'title' => 'Agenda Sekolah Desember 2026', 'coordinator_id' => 3, 'updated_by' => 2, 'created_at' => $t, 'updated_at' => $t,
                'body' => "• 7–11 Des: Sumatif Akhir Semester (SAS) Gasal\n• 14–16 Des: Remedial & pengayaan\n• 18 Des: Class meeting & lomba antarkelas\n• 19 Des: Pembagian rapor semester Gasal\n• 21 Des–2 Jan: Libur semester\n• 5 Jan 2027: Hari pertama semester Genap"],
            ['school_id' => $this->sid, 'kind' => 'briefing', 'title' => 'Briefing Guru Senin', 'coordinator_id' => 4, 'updated_by' => 2, 'created_at' => $t, 'updated_at' => $t,
                'body' => "1. Pengisian nilai SAS paling lambat Jumat.\n2. Wali kelas cek leger & catatan rapor.\n3. Piket guru minggu ini: tim Kesiswaan.\n4. Pastikan jurnal mengajar terisi tiap pertemuan."],
        ]);
        foreach (self::LIBRARY as [$title, $author, $cat, $subject, $url]) {
            DB::table('library_items')->insert(['school_id' => $this->sid, 'title' => $title, 'author' => $author, 'category' => $cat, 'subject' => $subject,
                'description' => 'Bahan belajar pilihan guru untuk semester Gasal.', 'type' => 'link', 'url' => $url, 'allow_download' => 0,
                'uploaded_by' => 3, 'uploader_name' => DB::table('teachers')->where('id', 1)->value('name'), 'created_at' => $t, 'updated_at' => $t]);
        }
    }

    private function notifications(): void
    {
        $admin = DB::table('users')->where('school_id', $this->sid)->where('role', 'admin')->value('id');
        $guru = $this->teacherUser[1] ?? null;
        $siswa = DB::table('students')->where('nis', '1001')->where('school_id', $this->sid)->value('user_id');
        $list = [
            [$admin, 'info', 'Laporan presensi mingguan siap', 'Rekap presensi 15–19 Des sudah bisa diunduh.', '#/rekap'],
            [$admin, 'info', '3 guru belum mengisi jurnal kemarin', 'Cek menu Jurnal untuk detailnya.', '#/jurnal'],
            [$admin, 'cbt', 'Paket soal baru menunggu review', 'Paket SAS dari guru mapel menunggu persetujuan.', '#/cbt'],
            [$guru, 'tugas', '12 siswa mengumpulkan tugas', 'Tugas Rangkuman Materi sudah dikumpulkan sebagian besar siswa.', '#/tugas'],
            [$guru, 'info', 'Pengumuman: Pembagian rapor', 'Pembagian rapor semester Gasal hari Sabtu, 19 Des.', '#/info'],
            [$guru, 'ekskul', 'Pendaftar ekskul baru', '3 siswa mendaftar ekstrakurikuler yang Anda bina.', '#/ekskul'],
            [$siswa, 'tugas', 'Tugas baru dari guru', 'Ada tugas baru yang perlu dikumpulkan minggu ini.', '#/tugas'],
            [$siswa, 'cbt', 'Ujian besok pukul 09.00', 'Siapkan diri untuk Ulangan Harian. Jangan lupa token dari pengawas.', '#/cbt'],
            [$siswa, 'info', 'Nilai tugas sudah keluar', 'Cek nilai dan umpan balik dari guru.', '#/tugas'],
            [$siswa, 'info', 'Pengumuman: Class meeting', 'Lomba antarkelas tanggal 18 Desember. Ayo ikut!', '#/info'],
        ];
        foreach ($list as $i => [$uid, $type, $title, $body, $url]) {
            if (! $uid) {
                continue;
            }
            $at = $this->now->subHours($i * 7 + 1)->utc();
            DB::table('user_notifications')->insert(['school_id' => $this->sid, 'user_id' => $uid, 'type' => $type, 'title' => $title, 'body' => $body,
                'url' => $url, 'read_at' => $i % 3 === 2 ? $at->addHour() : null, 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    // ── Panel pusat: sekolah klien, tagihan, karyawan, kas ───────────
    private function central(): void
    {
        $t = now();
        $schools = [[$this->sid, 'SMK Bina Husada Mandiri', 1176, 'paid']];
        foreach (self::CLIENTS as $i => [$name, $sub, $lvl, $students, $status]) {
            $id = DB::table('schools')->insertGetId(['name' => $name, 'subdomain' => 'dummy-'.$sub, 'access_code' => strtoupper(Str::random(6)), 'npsn' => (string) (20300000 + $i * 137),
                'level' => $lvl, 'address' => 'Jawa Barat', 'contact_name' => 'Operator '.$name, 'contact_phone' => '0812'.mt_rand(10000000, 99999999),
                'status' => $status, 'timezone' => 'Asia/Jakarta', 'plan' => 'all_service', 'student_quota' => $students + 100,
                'trial_ends_at' => $status === 'trial' ? $this->now->addDays(9)->utc() : null, 'active_until' => $status === 'active' ? '2027-06-30 16:59:59' : null,
                'suspended_at' => $status === 'suspended' ? $this->now->subDays(4)->utc() : null, 'suspended_reason' => $status === 'suspended' ? 'Tagihan belum dibayar' : null,
                'settings' => json_encode(['school_days' => [1, 2, 3, 4, 5]]), 'registered_via' => 'panel', 'verified_at' => $this->now->subMonths(4)->utc(),
                'created_at' => $this->now->subMonths(mt_rand(2, 8))->utc(), 'updated_at' => $t]);
            if ($status !== 'trial') {
                $schools[] = [$id, $name, $students, $status === 'active' ? 'paid' : 'unpaid'];
            }
        }
        $seq = 0;
        foreach ($schools as $k => [$id, $name, $count, $st]) {
            $unit = 1500;
            $months = 12;
            $gross = $count * $unit * $months;
            $code = 100 + $k * 7;
            $total = $gross + $code;
            $issued = $this->now->subDays(mt_rand(10, 60));
            $paid = $st === 'paid';
            $inv = DB::table('invoices')->insertGetId(['school_id' => $id, 'number' => 'INV/'.$issued->format('Y/m').'/'.str_pad((string) ++$seq, 5, '0', STR_PAD_LEFT),
                'type' => $k === 0 ? 'new' : 'renewal', 'status' => $st, 'student_count' => $count, 'months' => $months, 'unit_price' => $unit, 'gross' => $gross,
                'discount' => 0, 'tax' => 0, 'unique_code' => $code, 'total' => $total, 'paid_amount' => $paid ? $total : 0,
                'description' => "Langganan MyPresence $months bulan · $count siswa", 'lines' => json_encode([['label' => "$count siswa × Rp".number_format($unit, 0, ',', '.')." × $months bulan", 'amount' => $gross], ['label' => 'Kode unik pembayaran', 'amount' => $code]]),
                'period_start' => '2026-07-01', 'period_end' => '2027-06-30', 'due_at' => $issued->addDays(14)->utc(), 'paid_at' => $paid ? $issued->addDays(5)->utc() : null,
                'activated_at' => $paid ? $issued->addDays(5)->utc() : null, 'payment_method' => $paid ? 'transfer' : null, 'gateway' => 'manual',
                'created_at' => $issued->utc(), 'updated_at' => $t]);
            if ($paid) {
                $pid = DB::table('invoice_payments')->insertGetId(['invoice_id' => $inv, 'kind' => 'pelunasan', 'amount' => $total, 'paid_on' => $issued->addDays(5)->toDateString(),
                    'method' => 'transfer', 'ref' => 'TRF'.mt_rand(100000, 999999), 'created_by' => 1, 'created_at' => $t, 'updated_at' => $t]);
                DB::table('bank_mutations')->insert(['hash' => hash('sha256', "inv$inv"), 'trx_date' => $issued->addDays(5)->toDateString(),
                    'description' => 'TRSF E-BANKING CR '.strtoupper($name), 'direction' => 'in', 'amount' => $total, 'status' => 'matched',
                    'invoice_id' => $inv, 'invoice_payment_id' => $pid, 'batch' => 'mutasi-'.$this->now->format('Ym'), 'handled_by' => 1, 'handled_at' => $t, 'created_at' => $t, 'updated_at' => $t]);
            }
        }
        DB::table('bank_mutations')->insert([
            ['hash' => hash('sha256', 'm1'), 'trx_date' => $this->now->subDays(2)->toDateString(), 'description' => 'TRSF E-BANKING CR SMP NUSANTARA', 'direction' => 'in', 'amount' => 2400317,
                'status' => 'pending', 'batch' => 'mutasi-'.$this->now->format('Ym'), 'created_at' => $t, 'updated_at' => $t],
            ['hash' => hash('sha256', 'm2'), 'trx_date' => $this->now->subDays(3)->toDateString(), 'description' => 'BIAYA ADM BULANAN', 'direction' => 'out', 'amount' => 15000,
                'status' => 'pending', 'batch' => 'mutasi-'.$this->now->format('Ym'), 'created_at' => $t, 'updated_at' => $t],
        ]);

        $emp = [];
        foreach (self::EMPLOYEES as $i => [$name, $pos, $ws, $base, $alPos]) {
            $emp[] = ['id' => DB::table('employees')->insertGetId(['nik' => 'PT'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'name' => $name, 'position' => $pos,
                'work_status' => $ws, 'join_date' => '2025-0'.($i % 9 + 1).'-01', 'phone' => '0813'.mt_rand(10000000, 99999999), 'bank_name' => 'BCA',
                'bank_account' => (string) mt_rand(1000000000, 9999999999), 'bank_holder' => $name, 'base_salary' => $base, 'allowance_position' => $alPos,
                'allowance_meal' => 600000, 'allowance_transport' => 400000, 'bpjs_tk' => (int) ($base * 0.02), 'bpjs_kes' => (int) ($base * 0.01),
                'pph21' => $base > 6000000 ? (int) ($base * 0.025) : 0, 'other_deduction' => 0, 'active' => 1, 'created_at' => $t, 'updated_at' => $t]), 'name' => $name,
                'pos' => $pos, 'ws' => $ws, 'base' => $base, 'alPos' => $alPos];
        }
        foreach ([[2026, 10, 'dibayar'], [2026, 11, 'dibayar'], [2026, 12, 'belum']] as [$y, $m, $pay]) {
            $run = DB::table('payroll_runs')->insertGetId(['year' => $y, 'month' => $m, 'pay_date' => sprintf('%d-%02d-25', $y, $m), 'work_days' => 22,
                'company' => 'Parama Tech', 'created_by' => 1, 'created_at' => $t, 'updated_at' => $t]);
            foreach ($emp as $e) {
                $present = mt_rand(19, 22);
                $gross = $e['base'] + $e['alPos'] + 600000 + 400000;
                $ded = (int) ($e['base'] * 0.03) + ($e['base'] > 6000000 ? (int) ($e['base'] * 0.025) : 0);
                DB::table('payroll_items')->insert(['payroll_run_id' => $run, 'employee_id' => $e['id'], 'nik' => 'PT', 'name' => $e['name'], 'position' => $e['pos'],
                    'work_status' => $e['ws'], 'work_days' => 22, 'present_days' => $present, 'base_salary' => $e['base'], 'allowance_position' => $e['alPos'],
                    'allowance_meal' => 600000, 'allowance_transport' => 400000, 'overtime' => 0, 'bonus' => 0, 'gross' => $gross, 'bpjs_tk' => (int) ($e['base'] * 0.02),
                    'bpjs_kes' => (int) ($e['base'] * 0.01), 'pph21' => $e['base'] > 6000000 ? (int) ($e['base'] * 0.025) : 0, 'other_deduction' => 0, 'deductions' => $ded,
                    'net' => $gross - $ded, 'paid_on' => $pay === 'dibayar' ? sprintf('%d-%02d-25', $y, $m) : null, 'method' => 'transfer', 'pay_status' => $pay,
                    'paid_amount' => $pay === 'dibayar' ? $gross - $ded : 0, 'created_at' => $t, 'updated_at' => $t]);
            }
        }
        DB::table('payroll_items')->whereIn('employee_id', array_column($emp, 'id'))->update(['nik' => DB::raw('(SELECT nik FROM employees WHERE employees.id = payroll_items.employee_id)')]);

        $cash = [['in', 'saldo_awal', 25000000, 'Saldo awal buku kas', '2026-07-01'], ['in', 'jasa', 4500000, 'Jasa kustomisasi laporan sekolah', '2026-10-14'],
            ['out', 'server', 1850000, 'Sewa VPS & backup bulanan', '2026-11-03'], ['out', 'domain', 450000, 'Perpanjangan domain', '2026-11-08'],
            ['out', 'pemasaran', 2200000, 'Iklan media sosial', '2026-11-20'], ['out', 'software', 780000, 'Langganan layanan email', '2026-12-02'],
            ['out', 'server', 1850000, 'Sewa VPS & backup bulanan', '2026-12-03'], ['out', 'konsumsi', 650000, 'Rapat tim & klien', '2026-12-10'],
            ['in', 'bunga', 82000, 'Jasa giro bank', '2026-11-30'], ['out', 'biaya_bank', 15000, 'Biaya admin bulanan', '2026-11-30']];
        $codes = [];
        foreach ($cash as [$dir, $cat, $amt, $desc, $date]) {
            $prefix = ($dir === 'in' ? 'KM' : 'KK').'/'.substr($date, 0, 4).'/'.substr($date, 5, 2).'/';
            $codes[$prefix] = ($codes[$prefix] ?? 0) + 1;
            DB::table('cash_entries')->insert(['code' => $prefix.str_pad((string) $codes[$prefix], 4, '0', STR_PAD_LEFT), 'entry_date' => $date, 'direction' => $dir,
                'category' => $cat, 'amount' => $amt, 'description' => $desc, 'method' => 'transfer', 'created_by' => 1, 'created_at' => $t, 'updated_at' => $t]);
        }
    }

    // ── Helper ───────────────────────────────────────────────────────
    private function shuffled(array $a): array
    {
        for ($i = count($a) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
        }

        return $a;
    }

    private function personName(string $g): string
    {
        $first = $g === 'L' ? self::MALE : self::FEMALE;

        return $first[mt_rand(0, count($first) - 1)].' '.self::LAST[mt_rand(0, count(self::LAST) - 1)];
    }

    private const MALE = ['Ahmad', 'Rizky', 'Fajar', 'Dimas', 'Bagas', 'Raka', 'Arya', 'Yusuf', 'Ilham', 'Rafi', 'Galih', 'Farhan', 'Daffa', 'Naufal', 'Iqbal',
        'Hafiz', 'Bayu', 'Rendi', 'Aditya', 'Fikri', 'Akbar', 'Zaki', 'Reza', 'Alif', 'Satria', 'Gilang', 'Haikal', 'Dzaky', 'Kevin', 'Andika'];

    private const FEMALE = ['Aulia', 'Nabila', 'Salsabila', 'Putri', 'Zahra', 'Alya', 'Keisha', 'Nadia', 'Syifa', 'Anisa', 'Dewi', 'Rahma', 'Fitri', 'Intan',
        'Laras', 'Citra', 'Amelia', 'Kirana', 'Tiara', 'Nurul', 'Siti', 'Aisyah', 'Hana', 'Indah', 'Maharani', 'Azzahra', 'Vina', 'Yasmin', 'Sekar', 'Raisa'];

    private const LAST = ['Pratama', 'Saputra', 'Lestari', 'Wulandari', 'Hidayat', 'Nugroho', 'Ramadhan', 'Permata', 'Kurniawan', 'Maulana', 'Rahmawati',
        'Firmansyah', 'Setiawan', 'Anggraini', 'Wijaya', 'Kusuma', 'Hakim', 'Fauzi', 'Puspita', 'Sari', 'Hermawan', 'Gunawan', 'Utami', 'Rahman', 'Prasetyo',
        'Safitri', 'Aditama', 'Nuraini', 'Suryadi', 'Ardiansyah'];

    private const TEACHERS = ['Dra. Siti Nurhaliza, M.Pd.', 'Ahmad Fauzan, S.Pd.', 'Rina Marlina, S.Pd., M.Pd.', 'Budi Santoso, S.Kom.', 'Dewi Kartika, S.Kep., Ns.',
        'Hendra Gunawan, S.Pd.', 'Lilis Suryani, S.Pd.', 'Agus Setiawan, S.Ag.', 'Nur Aini, S.Si.', 'Yudi Hermawan, S.Pd.', 'Maya Puspitasari, S.Farm., Apt.',
        'Taufik Hidayat, S.Pd.', 'Ratna Sari, S.ST.', 'Eko Prasetyo, S.Pd.', 'Fitri Handayani, S.Pd.', 'Dedi Kurniawan, S.Par.', 'Indah Permatasari, S.Tr.Kes.',
        'Rudi Hartono, S.Pd.', 'Sri Wahyuni, S.Pd.', 'Andi Firmansyah, S.Or.', 'Wulan Dari, S.Pd.', 'Iwan Setiadi, S.E.', 'Nining Rahmawati, S.Kep., Ns.',
        'Asep Saepudin, S.Pd.I.', 'Yanti Susanti, S.Pd.', 'Hadi Wibowo, S.T.', 'Teti Herawati, S.Pd.', 'Joko Susilo, S.Pd.', 'Ani Rohani, S.Gz.',
        'Bambang Irawan, S.Pd.', 'Euis Komariah, S.Pd.', 'Rahmat Hidayat, S.Pd.', 'Siska Amelia, A.Md.Keb.', 'Wawan Kurnia, S.Tr.Par.', 'Dian Novitasari, S.Pd.',
        'Ujang Rahmat, S.Pd.', 'Lina Marlina, S.Psi.', 'Gugun Gunawan, S.Kom.', 'Rika Oktaviani, S.Pd.', 'Arif Budiman, S.Pd.', 'Neneng Hasanah, S.Ag.',
        'Fajar Sidik, S.Pd.', 'Tina Agustina, S.Tr.Kes.', 'Ridwan Kamil, S.Pd.', 'Elis Nurjanah, S.Pd.', 'Dadang Suherman, S.Pd.', 'Mira Lestari, S.E.',
        'Cecep Supriatna, S.Pd.', 'Popon Rohaeti, S.Pd.', 'Irfan Maulana, S.ST.Par.', 'Yeni Mulyani, S.Pd.', 'Ade Saputra, S.Pd.', 'Nia Kurniasih, S.Kep.', 'Opik Taufik, S.Pd.'];

    private const SUBJECTS = ['Pendidikan Agama Islam', 'Pendidikan Pancasila', 'Bahasa Indonesia', 'Matematika', 'Bahasa Inggris', 'Informatika',
        'Projek IPAS', 'Sejarah', 'PJOK', 'Seni Budaya', 'Dasar-dasar Farmasi', 'Kimia Farmasi', 'Farmakognosi', 'Farmakologi', 'Pelayanan Farmasi',
        'Dasar-dasar Keperawatan', 'Anatomi Fisiologi', 'Keperawatan Dasar', 'Kebutuhan Dasar Manusia', 'Komunikasi Keperawatan', 'Dasar-dasar Laboratorium Medik',
        'Hematologi', 'Kimia Klinik', 'Mikrobiologi', 'Imunoserologi', 'Dasar-dasar Kuliner', 'Pengolahan Makanan Indonesia', 'Pastry & Bakery',
        'Hidangan Kontinental', 'Tata Hidang', 'Dasar-dasar Perhotelan', 'Front Office', 'Housekeeping', 'Food & Beverage Service', 'Laundry',
        'Dasar-dasar Pemasaran', 'Pemasaran Digital', 'Komunikasi Bisnis', 'Administrasi Transaksi', 'Bisnis Online', 'Projek Kreatif & Kewirausahaan',
        'Bahasa Sunda', 'Bimbingan Konseling', 'Mata Pelajaran Pilihan', 'Praktik Kerja Lapangan', 'Kimia', 'Fisika', 'Biologi', 'Bahasa Jepang',
        'Bahasa Mandarin', 'Keselamatan Kerja', 'Gizi & Diet', 'Etika Profesi', 'Farmasetika', 'Manajemen Farmasi', 'Asuhan Keperawatan', 'Patologi',
        'Parasitologi', 'Bakteriologi', 'Sanitasi Hygiene', 'Kue Tradisional', 'Room Division', 'Pariwisata', 'Akuntansi Dasar', 'Ekonomi Bisnis',
        'Perkantoran', 'Desain Grafis', 'Fotografi Produk', 'Kepemimpinan', 'Literasi Digital', 'Tahfidz', 'Bahasa Arab', 'Kesehatan Lingkungan',
        'Farmasi Klinik', 'Pelayanan Prima', 'Manajemen Usaha', 'Statistika', 'Teknologi Pangan', 'Tata Boga', 'Penjualan'];

    private const TOPICS = ['Pengenalan konsep dasar', 'Diskusi kelompok & presentasi', 'Praktik terbimbing', 'Latihan soal & pembahasan', 'Studi kasus',
        'Praktikum di laboratorium', 'Penugasan proyek', 'Review materi & kuis', 'Analisis teks/data', 'Demonstrasi keterampilan', 'Refleksi pembelajaran',
        'Persiapan sumatif'];

    private const JOURNAL_NOTES = ['Siswa aktif bertanya.', 'Pembelajaran kondusif.', 'Beberapa siswa perlu pendampingan.', 'Materi selesai sesuai rencana.',
        'Lanjut praktik minggu depan.', 'Proyektor sempat bermasalah, diganti papan tulis.', ''];

    private const ASSIGNMENTS = [['Rangkuman Materi', 'Buat rangkuman materi minggu ini maksimal 2 halaman, tulis tangan lalu foto.'],
        ['Latihan Soal', 'Kerjakan latihan soal halaman 45–47. Tulis langkah pengerjaan.'], ['Proyek Kelompok', 'Buat poster/infografis bersama kelompok (3–4 orang).'],
        ['Laporan Praktikum', 'Susun laporan praktikum: tujuan, alat & bahan, langkah kerja, hasil, kesimpulan.'], ['Presentasi', 'Siapkan slide presentasi 5–8 halaman.'],
        ['Refleksi', 'Tuliskan refleksi singkat: apa yang sudah dipahami dan apa yang masih sulit.']];

    private const ANNOUNCEMENTS = [
        ['kurikulum', 'semua', 'Jadwal Pembagian Rapor Semester Gasal', "Pembagian rapor dilaksanakan Sabtu, 19 Desember 2026 pukul 08.00–11.00 di kelas masing-masing. Orang tua/wali diharapkan hadir."],
        ['kesiswaan', 'siswa', 'Class Meeting & Lomba Antarkelas', "Class meeting tanggal 16–18 Desember: futsal, voli, lomba kebersihan kelas, dan pentas seni. Daftarkan tim ke ketua kelas."],
        ['kepegawaian', 'guru', 'Batas Input Nilai SAS', "Mohon seluruh guru menyelesaikan input nilai SAS di Buku Nilai paling lambat Jumat, 11 Desember 2026."],
        ['sarpras', 'semua', 'Perawatan Laboratorium Farmasi', "Lab Farmasi ditutup sementara 14–15 Desember untuk perawatan. Praktikum dipindah ke Lab Kimia."],
        ['humas', 'semua', 'Kunjungan Industri ke Rumah Sakit Mitra', "Siswa kelas XI ASKEP & TLM akan berkunjung ke RS Mitra Sehat pada 10 Desember. Surat izin dibagikan wali kelas."],
        ['kurikulum', 'siswa', 'Jadwal Remedial', "Remedial dan pengayaan dilaksanakan 14–16 Desember sesuai jadwal di papan informasi. Cek nilai di aplikasi."],
        ['pramuka', 'siswa', 'Latihan Gabungan Pramuka', "Latihan gabungan Sabtu pagi di lapangan utama. Wajib seragam lengkap & membawa tongkat."],
        ['kesiswaan', 'semua', 'Gerakan Disiplin Datang Tepat Waktu', "Gerbang ditutup pukul 07.00. Presensi QR terlambat akan tercatat otomatis."],
        ['pmr', 'siswa', 'Donor Darah Bersama PMI', "PMR bekerja sama dengan PMI mengadakan donor darah untuk siswa usia 17+ dan guru."],
        ['kepegawaian', 'guru', 'Rapat Pleno Kenaikan Kelas', "Rapat pleno penilaian semester Gasal di aula, Kamis pukul 13.30. Wali kelas membawa leger."],
    ];

    private const EKSKUL = [['PRAMUKA', 'Pramuka', 'Organisasi', 5, 'Lapangan Utama'], ['PMR', 'Palang Merah Remaja', 'Organisasi', 3, 'Ruang UKS'],
        ['FUTSAL', 'Futsal', 'Olahraga', 2, 'Lapangan Futsal'], ['VOLI', 'Bola Voli', 'Olahraga', 4, 'Lapangan Voli'], ['PASKIBRA', 'Paskibra', 'Organisasi', 1, 'Lapangan Utama'],
        ['TARI', 'Tari Tradisional', 'Seni', 3, 'Aula'], ['ROHIS', 'Rohani Islam', 'Keagamaan', 5, 'Masjid Sekolah'], ['ENGLISH', 'English Club', 'Akademik', 2, 'Lab Bahasa']];

    private const EKSKUL_TOPICS = ['Latihan dasar & pemanasan', 'Teknik lanjutan', 'Simulasi lomba', 'Kekompakan tim', 'Evaluasi bulanan', 'Persiapan pentas/lomba'];

    private const CLASS_NOTES = ['Jam ke-3 kosong karena guru rapat, diganti tugas mandiri dari guru piket.', 'Kelas dibersihkan bersama setelah pulang, piket lengkap.',
        'Persiapan lomba kebersihan kelas: beli tanaman hias dari kas kelas.', 'Dua teman izin sakit, catatan pelajaran sudah dibagikan di grup kelas.',
        'Latihan pentas seni untuk class meeting setiap pulang sekolah.'];

    private const CBT_QUESTIONS = [
        ['Satuan dasar untuk mengukur massa dalam Sistem Internasional adalah…', ['gram', 'kilogram', 'miligram', 'ton'], 1],
        ['Alat yang digunakan untuk mengukur volume cairan secara teliti adalah…', ['gelas kimia', 'pipet volume', 'corong', 'cawan petri'], 1],
        ['Prinsip 5 benar dalam pemberian obat TIDAK termasuk…', ['benar obat', 'benar dosis', 'benar harga', 'benar waktu'], 2],
        ['Suhu penyimpanan obat dalam lemari pendingin umumnya…', ['-20 °C', '2–8 °C', '15–25 °C', '30–40 °C'], 1],
        ['Singkatan APD dalam keselamatan kerja adalah…', ['Alat Pelindung Diri', 'Alat Penunjang Data', 'Aturan Pakai Dosis', 'Area Penyimpanan Darurat'], 0],
        ['Cara mencuci tangan yang benar menurut WHO terdiri dari … langkah.', ['4', '5', '6', '8'], 2],
        ['Bentuk sediaan obat yang ditujukan untuk dioleskan pada kulit adalah…', ['tablet', 'salep', 'sirup', 'kapsul'], 1],
        ['Dokumen yang berisi permintaan obat dari dokter kepada apoteker disebut…', ['nota', 'resep', 'kuitansi', 'faktur'], 1],
        ['Limbah medis tajam seperti jarum suntik dibuang ke…', ['tempat sampah hitam', 'safety box', 'wastafel', 'kantong plastik biasa'], 1],
        ['Sikap tenaga kesehatan yang ramah dan menghargai pasien mencerminkan…', ['etika profesi', 'kecepatan kerja', 'keterampilan teknis', 'kemampuan bahasa'], 0],
    ];

    private const LIBRARY = [['Modul Dasar-dasar Farmasi Kelas X', 'Tim MGMP Farmasi', 'Modul Ajar', 'Dasar-dasar Farmasi', 'https://buku.kemdikbud.go.id/'],
        ['Anatomi & Fisiologi Manusia', 'Kemenkes RI', 'Buku Pelajaran', 'Anatomi Fisiologi', 'https://buku.kemdikbud.go.id/'],
        ['Kumpulan Latihan Soal Matematika SMK', 'MGMP Matematika', 'Latihan Soal', 'Matematika', 'https://buku.kemdikbud.go.id/'],
        ['Laskar Pelangi', 'Andrea Hirata', 'Fiksi & Novel', null, 'https://ipusnas.id/'],
        ['Kamus Istilah Kesehatan', 'Tim Penyusun', 'Referensi', null, 'https://kbbi.kemdikbud.go.id/'],
        ['Panduan Pastry & Bakery Dasar', 'MGMP Kuliner', 'Modul Ajar', 'Pastry & Bakery', 'https://buku.kemdikbud.go.id/']];

    private const CLIENTS = [['SMA Negeri 3 Cimahi', 'sman3cimahi', 'sma', 980, 'active'], ['SMP Islam Al-Hikmah', 'alhikmah', 'smp', 540, 'active'],
        ['SMK Teknologi Nusantara', 'smktekno', 'sma', 1320, 'active'], ['SD Plus Cendekia', 'sdcendekia', 'sd', 410, 'trial'],
        ['MA Darul Ulum', 'darululum', 'sma', 360, 'suspended'], ['SMP Negeri 12 Bandung', 'smpn12bdg', 'smp', 860, 'trial']];

    private const EMPLOYEES = [['Arief Wicaksono', 'Founder & Lead Developer', 'tetap', 9500000, 2000000], ['Salsa Ramadhani', 'Customer Success', 'tetap', 5200000, 500000],
        ['Reza Pahlevi', 'Backend Developer', 'kontrak', 7000000, 0], ['Nadia Putri', 'UI/UX Designer', 'kontrak', 6500000, 0],
        ['Fikri Ananda', 'Admin Keuangan', 'paruh_waktu', 3500000, 0], ['Aldi Saputra', 'Magang Support', 'magang', 1800000, 0]];
}
