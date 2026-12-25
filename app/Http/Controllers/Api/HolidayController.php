<?php

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\School;
use App\Services\Platform\AuditLogger;
use App\Support\Holidays;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hari libur sekolah (admin, kartu "Hari libur" di Pengaturan Presensi). Disimpan di settings.holidays.
 * Pada tanggal libur: scan QR ditutup, alpa otomatis tidak jalan, guru tidak wajib masuk kelas, rekap tidak menghitungnya.
 */
class HolidayController extends Controller
{
    private const MAX_DAYS = 120;

    private const MAX_ITEMS = 200;

    public function __construct(private TenantContext $tenant) {}

    public function index(): JsonResponse
    {
        $school = $this->tenant->get();

        return response()->json([
            'holidays' => array_map(fn ($h) => $h + ['school_days' => Holidays::weekdays($school, $h['start'], $h['end'])], $school->holidays()),
            'suggestion' => Holidays::suggestion($school),
            'grades' => array_values(array_map('strval', $school->grades())),
            'today' => $school->localNow()->toDateString(),
        ]);
    }

    /** Jumlah catatan alpa otomatis pada rentang (untuk peringatan sebelum menyimpan libur mundur). */
    public function autoAbsent(Request $request): JsonResponse
    {
        $school = $this->tenant->get();
        $d = $this->validated($request, $school, false);

        return response()->json(['count' => $this->autoAbsentQuery($school, $d['start'], $d['end'], $d['grades'])->count()]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $school = $this->tenant->get();
        $d = $this->validated($request, $school, true);

        $settings = $school->fresh()->settings ?? [];
        $list = array_values((array) ($settings['holidays'] ?? []));
        if (count($list) >= self::MAX_ITEMS) {
            throw ValidationException::withMessages(['start' => 'Daftar libur sudah penuh ('.self::MAX_ITEMS.'). Hapus libur tahun-tahun lalu.']);
        }
        $item = ['id' => Str::lower(Str::random(10)), 'name' => $d['name'], 'kind' => $d['kind'], 'start' => $d['start'], 'end' => $d['end'], 'grades' => $d['grades']];
        $list[] = $item;
        $settings['holidays'] = $list;
        $school->forceFill(['settings' => $settings])->save();

        $cleared = 0;
        if ($d['clear_auto']) {
            $cleared = $this->autoAbsentQuery($school, $d['start'], $d['end'], $d['grades'])->delete();
        }

        $when = $d['start'] === $d['end'] ? $d['start'] : $d['start'].' s.d. '.$d['end'];
        $audit->log('holiday.created', 'Hari libur ditambahkan: '.$d['name'].' ('.$when.($d['grades'] ? ', tingkat '.implode('/', $d['grades']) : '').')'
            .($cleared ? ', '.$cleared.' alpa otomatis dihapus' : ''), $school, $request->user(), ['holiday' => $item, 'cleared_auto_absent' => $cleared]);

        return response()->json(['holiday' => $item, 'cleared' => $cleared, 'message' => 'Hari libur disimpan.'.($cleared ? ' '.$cleared.' catatan alpa otomatis dihapus.' : '')], 201);
    }

    public function destroy(Request $request, string $id, AuditLogger $audit): JsonResponse
    {
        $school = $this->tenant->get();
        $settings = $school->fresh()->settings ?? [];
        $found = null;
        $list = array_values(array_filter((array) ($settings['holidays'] ?? []), function ($h) use ($id, &$found) {
            if (is_array($h) && (string) ($h['id'] ?? '') === $id) {
                $found = $h;

                return false;
            }

            return true;
        }));
        abort_unless($found, 404, 'Hari libur tidak ditemukan.');
        $settings['holidays'] = $list;
        $school->forceFill(['settings' => $settings])->save();
        $audit->log('holiday.deleted', 'Hari libur dihapus: '.($found['name'] ?? '-').' ('.($found['start'] ?? '').')', $school, $request->user(), ['holiday' => $found]);

        return response()->json(['message' => 'Hari libur dihapus. Tanggalnya kembali dihitung hari sekolah.']);
    }

    /** @return array{name:string,kind:string,start:string,end:string,grades:list<string>,clear_auto:bool} */
    private function validated(Request $request, School $school, bool $full): array
    {
        $grades = array_values(array_map('strval', $school->grades()));
        $data = $request->validate([
            'name' => [$full ? 'required' : 'nullable', 'string', 'max:80'],
            'kind' => [$full ? 'required' : 'nullable', Rule::in(Holidays::KINDS)],
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start'],
            'grades' => ['nullable', 'array'],
            'grades.*' => ['string', Rule::in($grades)],
            'clear_auto' => ['nullable', 'boolean'],
        ], [
            'end.after_or_equal' => 'Tanggal "Sampai" harus sama atau setelah tanggal "Mulai".',
            'grades.*.in' => 'Tingkat kelas tidak dikenal.',
        ]);
        $end = $data['end'] ?? $data['start'];
        if (CarbonImmutable::parse($data['start'])->diffInDays(CarbonImmutable::parse($end)) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['end' => 'Satu libur paling lama '.self::MAX_DAYS.' hari. Pecah menjadi beberapa libur bila perlu.']);
        }
        $sel = array_values(array_unique($data['grades'] ?? []));

        return ['name' => trim((string) ($data['name'] ?? '')), 'kind' => (string) ($data['kind'] ?? 'sekolah'), 'start' => $data['start'], 'end' => $end,
            // Semua tingkat dipilih = sama dengan semua kelas.
            'grades' => count($sel) >= count($grades) ? [] : $sel, 'clear_auto' => (bool) ($data['clear_auto'] ?? false)];
    }

    /** Alpa yang dibuat sistem (method auto) pada rentang s.d. hari ini. Hadir, S/I, dan koreksi guru tidak disentuh. */
    private function autoAbsentQuery(School $school, string $start, string $end, array $grades): Builder
    {
        $today = $school->localNow()->toDateString();

        return Attendance::query()
            ->where('status', AttendanceStatus::Absent->value)->where('method', AttendanceMethod::Auto->value)
            ->where('date', '>=', $start)->where('date', '<=', min($end, $today))
            ->when($grades !== [], fn ($q) => $q->whereIn('classroom_id', Classroom::query()->whereIn('grade', $grades)->pluck('id')));
    }
}
