<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Services\AttendanceRecap;
use App\Tenancy\TenantContext;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rekap absensi bulanan / semester per kelas: tampilan aplikasi (JSON), unduh Excel, unduh PDF.
 * GET /api/classrooms/{id}/attendance-recap?bulan=2026-11  |  ?semester=ganjil&tahun=2026/2027
 * GET /api/classrooms/{id}/attendance-recap/export?format=xlsx|pdf&...
 */
class AttendanceRecapController extends Controller
{
    public function __construct(private TenantContext $tenant, private AttendanceRecap $recap) {}

    public function show(Request $request, Classroom $classroom): JsonResponse
    {
        $r = $this->build($request, $classroom);
        $school = $this->tenant->get();
        $year = $school->currentAcademicYear();
        $start = (int) substr($year, 0, 4);

        return response()->json($r + [
            // Pilihan periode untuk aplikasi: 12 bulan terakhir & tahun ajaran berjalan + sebelumnya.
            'months' => collect(range(0, 11))->map(function (int $i) use ($school) {
                $d = $school->localNow()->startOfMonth()->subMonths($i);

                return ['value' => $d->format('Y-m'), 'label' => $d->translatedFormat('F Y')];
            })->all(),
            'years' => [$year, ($start - 1).'/'.$start],
            'current_semester' => (int) $school->localNow()->format('n') >= 7 ? 'ganjil' : 'genap',
        ]);
    }

    public function export(Request $request, Classroom $classroom): Response
    {
        $format = $request->validate(['format' => ['required', 'in:xlsx,pdf']])['format'];
        $r = $this->build($request, $classroom);
        $name = AttendanceRecap::filename($r);

        return $format === 'xlsx' ? $this->xlsx($r, $name) : $this->pdf($r, $name);
    }

    private function build(Request $request, Classroom $classroom): array
    {
        abort_unless(AttendanceRecap::canView($request->user(), $classroom), 403, 'Rekap kelas ini hanya untuk admin, wali kelas, dan guru yang mengajar di kelas ini.');
        $q = $request->validate([
            'bulan' => ['nullable', 'string', 'max:7'],
            'semester' => ['nullable', 'in:ganjil,genap'],
            'tahun' => ['nullable', 'string', 'max:9'],
        ]);
        $school = $this->tenant->get();

        return $this->recap->build($school, $classroom->loadMissing('homeroomTeacher:id,name'), AttendanceRecap::period($school, $q));
    }

    private function xlsx(array $r, string $name): Response
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rkp').'.xlsx';
        $w = new Writer;
        $w->openToFile($tmp);
        $w->getCurrentSheet()->setName(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '-', $r['classroom']['name']), 0, 31) ?: 'Rekap');
        $bold = (new Style)->setFontBold();
        $add = fn (array $v, ?Style $s = null) => $w->addRow(Row::fromValues($v, $s));

        $add(['REKAP ABSENSI SISWA'], $bold);
        $add(['Sekolah', $r['school']['name']]);
        $add(['Kelas', $r['classroom']['name']]);
        $add(['Wali kelas', $r['classroom']['homeroom'] ?? '-']);
        $add(['Periode', $r['period']['label']]);
        $add(['Hari efektif', $r['effective_days'].' hari sekolah (dihitung '.$r['counted_from'].' s.d. '.$r['counted_until'].')']);
        $add([]);

        $daily = $r['dates'];
        $head = ['No', 'NIS', 'Nama'];
        foreach ($daily as $d) {
            $head[] = (string) $d['day'];
        }
        $add([...$head, 'Hadir', 'Sakit', 'Izin', 'Alpa', 'Terlambat', '% Hadir', 'Keterangan'], $bold);
        foreach ($r['rows'] as $row) {
            $cells = [$row['no'], (string) $row['student']['nis'], $row['student']['name']];
            foreach ($daily as $d) {
                $cells[] = ! empty($d['holiday']) ? 'L' : ($row['days'][$d['date']] ?? ($d['school_day'] ? '' : '-'));
            }
            $add([...$cells, $row['H'], $row['S'], $row['I'], $row['A'], $row['late'], $row['percent'] ?? '', $row['note']]);
        }
        $t = $r['totals'];
        $add([...array_fill(0, 3 + count($daily), ''), $t['H'], $t['S'], $t['I'], $t['A'], $t['late'], '', 'Jumlah'], $bold);
        $add([]);
        $add(['Keterangan: H = hadir, HT = hadir terlambat, S = sakit, I = izin, A = alpa (tanpa keterangan), L = libur, - = bukan hari sekolah.']);
        $add(['Dibuat dari MyPresence pada '.$r['generated_at'].'.']);
        $w->close();

        return response()->download($tmp, $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    private function pdf(array $r, string $name): Response
    {
        $cache = storage_path('framework/cache/dompdf');
        if (! is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }
        $opt = new Options;
        $opt->set('isRemoteEnabled', false);   // tidak pernah memuat berkas dari internet
        $opt->set('isPhpEnabled', false);
        $opt->set('defaultFont', 'DejaVu Sans');
        $opt->setChroot(base_path());
        $opt->setFontDir($cache);
        $opt->setFontCache($cache);
        $opt->setTempDir(sys_get_temp_dir());

        $pdf = new Dompdf($opt);
        $pdf->loadHtml(view('pdf.attendance-recap', ['r' => $r])->render(), 'UTF-8');
        $pdf->setPaper('A4', $r['dates'] ? 'landscape' : 'portrait');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"; filename*=UTF-8\'\''.rawurlencode($name.'.pdf'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
