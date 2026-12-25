@php
    /** @var array $r hasil App\Services\AttendanceRecap::build() */
    $daily = $r['dates'];
    $t = $r['totals'];
@endphp
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Rekap Absensi {{ $r['classroom']['name'] }} — {{ $r['period']['label'] }}</title>
<style>
    @page { margin: 14mm 10mm 14mm 10mm; }
    * { font-family: "DejaVu Sans", sans-serif; }
    body { font-size: {{ $daily ? '7.5px' : '10px' }}; color: #111; }
    h1 { font-size: 14px; margin: 0 0 2px; letter-spacing: .5px; }
    .meta { margin: 0 0 8px; font-size: 9.5px; }
    .meta td { padding: 1px 8px 1px 0; border: 0; }
    table.rk { width: 100%; border-collapse: collapse; }
    table.rk th, table.rk td { border: 0.6px solid #555; padding: {{ $daily ? '2px 1px' : '4px 5px' }}; text-align: center; }
    table.rk th { background: #e8edf5; font-weight: bold; }
    table.rk td.nm { text-align: left; white-space: nowrap; }
    table.rk td.off, table.rk th.off { background: #f1f1f1; color: #888; }
    .A { color: #b91c1c; font-weight: bold; }
    .S { color: #a16207; }
    .I { color: #1d4ed8; }
    .tot td { font-weight: bold; background: #f6f8fb; }
    .foot { margin-top: 8px; font-size: 8.5px; color: #444; }
    .sign { margin-top: 18px; width: 100%; }
    .sign td { border: 0; width: 50%; font-size: 9.5px; vertical-align: top; }
</style>
</head>
<body>
<h1>REKAP ABSENSI SISWA</h1>
<table class="meta">
    <tr><td>Sekolah</td><td>: <b>{{ $r['school']['name'] }}</b></td><td>Periode</td><td>: <b>{{ $r['period']['label'] }}</b></td></tr>
    <tr><td>Kelas</td><td>: <b>{{ $r['classroom']['name'] }}</b></td><td>Hari efektif</td><td>: {{ $r['effective_days'] }} hari sekolah ({{ \Carbon\Carbon::parse($r['counted_from'])->translatedFormat('j M Y') }} s.d. {{ \Carbon\Carbon::parse($r['counted_until'])->translatedFormat('j M Y') }})</td></tr>
    <tr><td>Wali kelas</td><td>: {{ $r['classroom']['homeroom'] ?? '-' }}</td><td></td><td></td></tr>
</table>

<table class="rk">
    <thead>
    <tr>
        <th>No</th><th>NIS</th><th>Nama</th>
        @foreach ($daily as $d)
            <th class="{{ $d['school_day'] ? '' : 'off' }}">{{ $d['day'] }}</th>
        @endforeach
        <th>H</th><th>S</th><th>I</th><th>A</th><th>{{ $daily ? 'T' : 'Terlambat' }}</th><th>%</th>
        @unless ($daily)<th>Keterangan</th>@endunless
    </tr>
    </thead>
    <tbody>
    @forelse ($r['rows'] as $row)
        <tr>
            <td>{{ $row['no'] }}</td>
            <td>{{ $row['student']['nis'] }}</td>
            <td class="nm">{{ $row['student']['name'] }}@if ($daily && $row['note']) <i>({{ $row['note'] }})</i>@endif</td>
            @foreach ($daily as $d)
                @php $v = ! empty($d['holiday']) ? 'L' : ($row['days'][$d['date']] ?? ''); @endphp
                <td class="{{ $d['school_day'] ? '' : 'off' }} {{ substr($v, 0, 1) }}">{{ $v !== '' ? $v : ($d['school_day'] ? '' : '-') }}</td>
            @endforeach
            <td>{{ $row['H'] }}</td><td class="S">{{ $row['S'] }}</td><td class="I">{{ $row['I'] }}</td><td class="A">{{ $row['A'] }}</td>
            <td>{{ $row['late'] }}</td>
            <td>{{ $row['percent'] === null ? '-' : rtrim(rtrim(number_format($row['percent'], 1, ',', ''), '0'), ',') }}</td>
            @unless ($daily)<td class="nm">{{ $row['note'] }}</td>@endunless
        </tr>
    @empty
        <tr><td colspan="{{ 10 + count($daily) }}">Belum ada siswa di kelas ini.</td></tr>
    @endforelse
    @if ($r['rows'])
        <tr class="tot">
            <td colspan="{{ 3 + count($daily) }}" style="text-align:right">Jumlah</td>
            <td>{{ $t['H'] }}</td><td>{{ $t['S'] }}</td><td>{{ $t['I'] }}</td><td>{{ $t['A'] }}</td><td>{{ $t['late'] }}</td><td></td>
            @unless ($daily)<td></td>@endunless
        </tr>
    @endif
    </tbody>
</table>

<p class="foot">
    Keterangan: H = hadir{{ $daily ? ', HT = hadir terlambat' : '' }}, S = sakit, I = izin, A = alpa (tanpa keterangan){{ $daily ? ', L = libur, - = bukan hari sekolah, T = jumlah terlambat' : '' }}.
    % = hadir dibanding hari efektif. Dibuat dari MyPresence pada {{ $r['generated_at'] }}.
</p>

<table class="sign">
    <tr>
        <td></td>
        <td>Mengetahui,<br>Wali Kelas {{ $r['classroom']['name'] }}<br><br><br><br><b>{{ $r['classroom']['homeroom'] ?? '................................' }}</b></td>
    </tr>
</table>
</body>
</html>
