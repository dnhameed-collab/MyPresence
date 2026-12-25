@extends('portal.layout')
@section('title', 'Tahun Ajaran')
@section('content')
@php
    $cls = collect($p['classes']); $total = $cls->sum(fn ($c) => count($c['students']));
    $months = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    $bls = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $C = fn (string $d) => \Carbon\CarbonImmutable::parse($d);
    $fmt = fn (string $d) => $C($d)->day.' '.$months[$C($d)->month - 1].' '.$C($d)->year;
    $fmtS = fn (string $d) => $C($d)->day.' '.$bls[$C($d)->month - 1].' '.$C($d)->year;
    $wd = function (string $a, string $b) use ($C) { $n = 0; for ($d = $C($a); $d->lte($C($b)); $d = $d->addDay()) { $n += $d->isWeekday() ? 1 : 0; } return $n; };
    $today = $school->localNow()->toDateString();
    $year = $p['from'];
    $gen = $semester === 'Genap';
    [$ta, $tb] = $range;
    $f = $calForm;
    $ysParts = array_map('intval', explode('-', $yearStart)); [$ysm, $ysd] = $ysParts;
    $scheduled = $cal['scheduled'] ?? null;
    $tabs = ['periode' => ['Periode semester', 'calendar'], 'tutup' => ['Tutup tahun & kelulusan', 'certificate'], 'riwayat' => ['Riwayat', 'history']];
@endphp
<h2>Tahun Ajaran &amp; Kelulusan</h2>
<p class="ket sub">Atur kalender semester, mulai semester Genap, lalu tutup tahun ajaran di akhir Genap. Satu periode berlaku untuk semua modul: Leger Rapor, Daftar Nilai, CBT, dan jurnal.</p>
@if ($errors->any())<div class="alert er">{{ $errors->first() }}</div>@endif

<nav class="ty-tabs" aria-label="Bagian">
  @foreach ($tabs as $k => [$label, $icon])
    <a href="{{ route('portal.year', ['tab' => $k]) }}" class="{{ $tab === $k ? 'on' : '' }}" @if ($tab === $k) aria-current="page" @endif><x-ti :n="$icon"/>{{ $label }}</a>
  @endforeach
</nav>

@if ($tab === 'periode')
@php
    // Kartu periode aktif + timeline
    if ($cal) { [$gs, $ge, $ns, $ne] = [$cal['gasal_start'], $cal['gasal_end'], $cal['genap_start'], $cal['genap_end']]; }
    [$a, $b] = $cal ? ($gen ? [$ns, $ne] : [$gs, $ge]) : [$ta, $tb];
    $span = max(1, $C($ta)->diffInDays($C($tb)));
    $pc = fn (string $d) => round(min(max($C($ta)->diffInDays($C($d), false) / $span * 100, 0), 100), 2);
    $msgs = [];
    if (! $cal) {
        $msgs[] = ['wr', 'Kalender semester '.$year.' belum diisi. Isi awal & akhir semester Gasal dan Genap di bawah, lalu simpan. Setelah itu tombol <b>Mulai semester Genap</b> bisa dipakai.'];
    } elseif (! $gen) {
        if ($scheduled) {
            $msgs[] = ['ok', 'Pergantian terjadwal: periode pindah ke <b>Genap</b> otomatis pada <b>'.e($fmt($ns)).'</b> (pagi hari) · '.e(\App\Services\Lifecycle\SemesterChange::optionText($scheduled)).'.'];
        } elseif ($today <= $ge) {
            $msgs[] = ['in', 'Semester Gasal berakhir <b>'.e($fmt($ge)).'</b> ('.$C($today)->diffInDays($C($ge)).' hari lagi). Semester Genap '.($cal['mode'] === 'auto' ? 'otomatis dimulai' : 'dijadwalkan mulai').' <b>'.e($fmt($ns)).'</b>.'];
        } elseif ($today < $ns) {
            $h = (int) $C($today)->diffInDays($C($ns));
            $msgs[] = [$h <= 7 ? 'wr' : 'in', 'Libur semester. Genap mulai <b>'.e($fmt($ns)).'</b> ('.$h.' hari lagi).'.($cal['mode'] === 'auto' ? ' Periode akan pindah otomatis.' : ($h <= 7 ? ' Siapkan pergantian, atau jadwalkan sekarang lewat <b>Mulai semester Genap</b>.' : ''))];
        } else {
            $msgs[] = ['er', 'Tanggal awal Genap ('.e($fmt($ns)).') sudah lewat '.(int) $C($ns)->diffInDays($C($today)).' hari, tapi periode masih <b>Gasal</b>. Nilai, CBT, dan jurnal baru masih tercatat ke Gasal. Tekan <b>Mulai semester Genap</b>.'];
        }
    } else {
        $msgs[] = $today > $ne ? ['wr', 'Semester Genap berakhir '.e($fmt($ne)).'. Lanjutkan ke <b>Tutup tahun ajaran</b> untuk kenaikan kelas &amp; kelulusan.'] : ['ok', 'Semester Genap berjalan. Akhir Genap <b>'.e($fmt($ne)).'</b>, setelah itu Tutup Tahun Ajaran.'];
    }
    if ($gen && $lastSwitch && $lastSwitch->canUndo()) {
        $msgs[] = ['in', 'Pergantian ke Genap bisa dibatalkan sampai '.e($lastSwitch->undoUntil()->timezone($school->timezone)->translatedFormat('j M Y H.i')).'. <a class="linkbtn" href="'.e(route('portal.year', ['tab' => 'riwayat'])).'">Buka Riwayat</a>'];
    }
    $gasalTerm = 'Gasal '.$year;
@endphp
<div class="card">
  <div class="ty-hero">
    <div>
      <div class="ty-kick">Periode aktif</div>
      <h3>Semester {{ $semester }} {{ $year }} <span class="pl ok" style="vertical-align:middle">aktif</span></h3>
      <div class="mu">@if ($cal){{ $fmt($a) }} – {{ $fmt($b) }} · {{ $scheduled ? 'pergantian terjadwal' : ($cal['mode'] === 'auto' ? 'pergantian otomatis' : 'pergantian manual') }}@else Tahun ajaran {{ $fmt($ta) }} – {{ $fmt($tb) }}@endif</div>
      @if ($cal)
        @php $tot = $C($a)->diffInDays($C($b)) + 1; $ke = (int) min(max($C($a)->diffInDays($C($today), false) + 1, 0), $tot); @endphp
        <div class="ty-stat">
          @if ($today < $a)<div><b>{{ (int) $C($today)->diffInDays($C($a)) }} hari</b><span>lagi semester {{ $semester }} dimulai</span></div>
          @elseif ($today <= $b)<div><b>Minggu ke-{{ (int) ceil($ke / 7) }}</b><span>hari ke-{{ $ke }} dari {{ $tot }}</span></div><div><b>{{ (int) $C($today)->diffInDays($C($b)) }} hari</b><span>lagi sampai akhir {{ $semester }}</span></div>
          @else<div><b>Selesai</b><span>semester {{ $semester }} berakhir {{ $fmtS($b) }}</span></div>@endif
          <div><b>{{ $wd($a, $b) }}</b><span>hari efektif (Sen–Jum)</span></div>
          @unless ($gen)<div><b>{{ $fmtS($ns) }}</b><span>awal semester Genap</span></div>@endunless
        </div>
      @endif
    </div>
    <div class="ty-row" style="justify-content:flex-end">
      @if (! $gen && $cal)
        @if ($scheduled)
          <form method="post" action="{{ route('portal.year.genap.cancel') }}">@csrf<button class="btn o" type="submit" data-confirm="Batalkan jadwal pergantian ke semester Genap?"><x-ti n="x"/>Batalkan jadwal</button></form>
        @endif
        <a class="btn" href="#mulai-genap" data-open="mulai-genap"><x-ti n="{{ $scheduled ? 'edit' : 'arrow-right' }}"/>{{ $scheduled ? 'Ubah pergantian' : 'Mulai semester Genap' }}</a>
      @elseif ($gen)
        <a class="btn o" href="{{ route('portal.year', ['tab' => 'tutup']) }}"><x-ti n="certificate"/>Tutup tahun ajaran</a>
      @endif
    </div>
    @if ($cal)
      <div class="ty-tl">
        <div class="ty-bar">
          <div class="ty-gap" style="left:{{ $pc($ge) }}%;width:{{ max(0, $pc($ns) - $pc($ge)) }}%"></div>
          <div class="ty-seg gasal {{ $gen ? '' : 'act' }}" style="left:{{ $pc($gs) }}%;width:{{ $pc($ge) - $pc($gs) }}%">Gasal</div>
          <div class="ty-seg genap {{ $gen ? 'act' : '' }}" style="left:{{ $pc($ns) }}%;width:{{ $pc($ne) - $pc($ns) }}%">Genap</div>
          @if ($today >= $ta && $today <= $tb)<div class="ty-now" style="left:{{ $pc($today) }}%"><span>{{ $C($today)->day }} {{ $bls[$C($today)->month - 1] }}</span></div>@endif
        </div>
        <div class="ty-axis">@for ($i = 0; $i < 12; $i += 2)@php $d = $C($ta)->startOfMonth()->addMonths($i); @endphp<span>{{ $bls[$d->month - 1] }} {{ substr((string) $d->year, 2) }}</span>@endfor<span>{{ $bls[$C($tb)->month - 1] }} {{ substr((string) $C($tb)->year, 2) }}</span></div>
      </div>
    @endif
  </div>
  <div class="ty-msgs">@foreach ($msgs as [$t, $m])<div class="ty-msg {{ $t }}"><x-ti :n="$t === 'ok' ? 'circle-check' : ($t === 'in' ? 'info-circle' : 'alert-triangle')"/><span>{!! $m !!}</span></div>@endforeach</div>
  @if (in_array($gasalTerm, $lockedTerms, true) && $gen)
    <form method="post" action="{{ route('portal.year.lock') }}" class="ty-row" style="margin-top:10px">@csrf<input type="hidden" name="term" value="{{ $gasalTerm }}"><input type="hidden" name="locked" value="0">
      <span class="mu"><x-ti n="lock"/> Nilai {{ $gasalTerm }} dikunci (Daftar Nilai hanya lihat).</span><button class="linkbtn" type="submit" data-confirm="Buka kunci nilai {{ $gasalTerm }}? Guru bisa mengubah nilai Gasal lagi.">Buka kunci untuk perbaikan</button></form>
  @elseif ($gen && ($lastSwitch?->options['lock'] ?? null) !== null)
    <form method="post" action="{{ route('portal.year.lock') }}" class="ty-row" style="margin-top:10px">@csrf<input type="hidden" name="term" value="{{ $gasalTerm }}"><input type="hidden" name="locked" value="1">
      <span class="mu">Nilai {{ $gasalTerm }} masih bisa diubah guru.</span><button class="linkbtn" type="submit">Kunci sekarang</button></form>
  @endif
</div>

@if (! $gen && $cal)
<details class="card ty-wiz" id="mulai-genap" @if ($errors->has('confirm') || $errors->has('semester')) open @endif>
  <summary class="ty-h"><x-ti n="arrow-right"/><b>{{ $scheduled ? 'Ubah pergantian ke semester Genap' : 'Mulai semester Genap '.$year }}</b> <span class="mu" style="font-weight:400;font-size:12.5px">· klik untuk membuka</span></summary>
  <form method="post" action="{{ route('portal.year.genap') }}">@csrf
    <div class="ty-step"><i>1</i><b>Periksa semester Gasal</b> <span class="mu">peringatan saja, tidak menghalangi</span></div>
    @foreach ($preflight as [$st, $title, $note])
      <div class="ty-chk"><x-ti :n="$st === 'ok' ? 'circle-check' : 'alert-triangle'" style="color:var(--{{ $st }})"/><span><b>{{ $title }}</b><small>{{ $note }}</small></span></div>
    @endforeach
    <div class="ty-step"><i>2</i><b>Pilihan</b></div>
    <div class="form-grid">
      @if ($today < $ns)
        <div><label for="g-when">Berlaku mulai</label>
          <select id="g-when" name="when"><option value="jadwal" @selected(old('when', 'jadwal') === 'jadwal')>Sesuai kalender: {{ $fmt($ns) }} (pindah otomatis)</option><option value="now" @selected(old('when') === 'now')>Hari ini, {{ $fmt($today) }}</option></select>
          <span class="mu">Sesuai kalender: periode tetap Gasal sampai tanggal itu. Hari ini: {{ $today <= $ge ? 'akhir Gasal diubah menjadi '.$fmt($C($today)->subDay()->toDateString()) : 'awal Genap di kalender diubah menjadi hari ini' }}.</span></div>
      @else
        <input type="hidden" name="when" value="now">
      @endif
      <div><label for="g-lock">Nilai &amp; Daftar Nilai Gasal</label>
        <select id="g-lock" name="lock"><option value="kunci" @selected(old('lock', $scheduled['lock'] ?? 'kunci') === 'kunci')>Kunci (hanya lihat). Admin bisa membuka bila ada perbaikan</option><option value="buka" @selected(old('lock', $scheduled['lock'] ?? '') === 'buka')>Tetap bisa diubah guru</option></select></div>
      <div><label for="g-sch">Jadwal KBM ({{ $schedules }} baris)</label>
        <select id="g-sch" name="schedules"><option value="tetap" @selected(old('schedules', $scheduled['schedules'] ?? 'tetap') === 'tetap')>Tetap dipakai di semester Genap</option><option value="arsip" @selected(old('schedules', $scheduled['schedules'] ?? '') === 'arsip')>Arsipkan lalu kosongkan (impor jadwal Genap)</option></select></div>
    </div>
    <label class="check"><input type="checkbox" name="notify" value="1" style="width:auto" @checked(old('notify', $scheduled['notify'] ?? true))> Kirim pemberitahuan ke semua guru &amp; siswa bahwa semester Genap {{ $year }} dimulai</label>
    <div class="ty-step"><i>3</i><b>Konfirmasi</b></div>
    <div class="alert wr" style="margin-bottom:10px">Bisa dibatalkan dalam <b>{{ \App\Models\SemesterSwitch::UNDO_DAYS }} hari</b> lewat tab Riwayat. Siswa, kelas, wali kelas, kas, dan anggota ekskul tidak berubah.</div>
    <div class="form-grid"><div><label for="g-conf">{{ $twoFactor ? 'Kode 2FA (aplikasi authenticator)' : 'Ketik GENAP untuk konfirmasi' }}</label>
      <input id="g-conf" name="confirm" required autocomplete="one-time-code" maxlength="20" inputmode="{{ $twoFactor ? 'numeric' : 'text' }}" placeholder="{{ $twoFactor ? '' : 'GENAP' }}"></div></div>
    <button class="btn" type="submit" style="margin-top:12px"><x-ti n="check"/>{{ $today < $ns ? 'Simpan pergantian' : 'Mulai semester Genap' }}</button>
  </form>
</details>
@endif

<form class="card" method="post" action="{{ route('portal.year.calendar') }}" id="ty-cal" autocomplete="off">@csrf
  <div class="ty-row" style="justify-content:space-between">
    <div style="flex:1;min-width:240px">
      <div class="ty-h"><x-ti n="calendar-week"/><b>Kalender semester tahun ajaran {{ $year }}</b></div>
      <div class="ket mu">Isi manual sesuai kalender pendidikan sekolah (tanggal / bulan / tahun). Tahun ajaran {{ $year }} berlangsung <b>{{ $fmt($ta) }} s.d. {{ $fmt($tb) }}</b>. Libur semester agar tidak tercatat alpa: <a href="/admin#/pengaturan">Atur hari libur →</a></div>
    </div>
    <span class="pl {{ $cal ? 'ok' : 'wr' }}">{{ $cal ? 'Tersimpan' : 'Belum disimpan · usulan' }}</span>
  </div>
  <div class="sc" style="margin-top:12px">
    <table class="ty-cal" data-ta="{{ $ta }}" data-tb="{{ $tb }}">
      <thead><tr><th>Semester</th><th>Awal semester</th><th>Akhir semester</th><th>Lama</th></tr></thead>
      <tbody>
      @foreach (['gasal' => ['1', 'Gasal'], 'genap' => ['2', 'Genap']] as $sk => [$no, $name])
        @php $ro = $sk === 'gasal' && $gen; @endphp
        <tr>
          <td><div class="ty-sem"><span class="ty-dot {{ $sk }}">{{ $no }}</span><div><b>{{ $name }}</b><div class="mu">{{ $sk === 'gasal' ? ($gen ? 'Selesai' : ($today < $f['gasal_start'] ? 'Belum mulai' : 'Berjalan')) : ($gen ? 'Berjalan' : 'Belum mulai') }}</div></div></div></td>
          @foreach (['start' => 'Awal', 'end' => 'Akhir'] as $pk => $pl)
            @php $key = $sk.'_'.$pk; $v = $C($f[$key]); $ov = fn ($part, $def) => (int) old("cal.$key.$part", $def); $yy = [$C($ta)->year, $C($ta)->year + 1]; @endphp
            <td data-l="{{ $pl }} semester {{ $name }}">
              <div class="ty-date {{ $ro ? 'ro' : '' }} {{ $errors->has("cal.$key") ? 'bad' : '' }}" data-k="{{ $key }}">
                <select name="cal[{{ $key }}][d]" aria-label="Tanggal {{ strtolower($pl) }} {{ $name }}">@for ($i = 1; $i <= 31; $i++)<option value="{{ $i }}" @selected($ov('d', $v->day) === $i)>{{ $i }}</option>@endfor</select>
                <select name="cal[{{ $key }}][m]" aria-label="Bulan {{ strtolower($pl) }} {{ $name }}">@foreach ($months as $i => $m)<option value="{{ $i + 1 }}" @selected($ov('m', $v->month) === $i + 1)>{{ $m }}</option>@endforeach</select>
                <select name="cal[{{ $key }}][y]" aria-label="Tahun {{ strtolower($pl) }} {{ $name }}">@foreach ($yy as $y)<option value="{{ $y }}" @selected($ov('y', $v->year) === $y)>{{ $y }}</option>@endforeach</select>
              </div>
              <div class="ty-fmt" data-f="{{ $key }}">{{ ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'][$v->dayOfWeek] }}, {{ $v->format('d/m/Y') }}</div>
            </td>
          @endforeach
          <td data-l="Lama"><div class="ty-dur" data-dur="{{ $sk }}"><b>{{ (int) round($C($f[$sk.'_start'])->diffInDays($C($f[$sk.'_end'])) / 7) }} minggu</b><span class="mu">{{ $wd($f[$sk.'_start'], $f[$sk.'_end']) }} hari efektif</span></div></td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>
  <div class="ty-msgs" id="ty-calmsg"></div>
  <div style="margin-top:16px">
    <b style="font-size:14px">Cara pergantian ke semester Genap</b>
    <div class="ty-opts">
      <label class="ty-opt"><input type="radio" name="mode" value="manual" @checked(old('mode', $f['mode']) === 'manual')><span><b>Manual oleh admin</b>Admin menekan <i>Mulai semester Genap</i> (bisa dijadwalkan). Pengingat H-7, hari-H, dan H+7.</span></label>
      <label class="ty-opt"><input type="radio" name="mode" value="auto" @checked(old('mode', $f['mode']) === 'auto')><span><b>Otomatis sesuai tanggal</b>Periode pindah ke Genap pada pagi tanggal awal Genap (nilai Gasal dikunci, jadwal tetap, guru &amp; siswa diberi tahu). Admin juga diberi tahu.</span></label>
    </div>
  </div>
  <div class="ty-foot">
    <span class="mu">{{ $gen ? 'Semester Gasal sudah selesai: tanggalnya dikunci. Tanggal Genap masih bisa disesuaikan.' : 'Mengubah tanggal tidak memindahkan nilai atau absensi yang sudah tercatat.' }}</span>
    <div class="ty-row">
      <a class="linkbtn" href="#ty-awal" data-open="ty-awal">Atur awal tahun ajaran{{ $canSetYear ? ' / koreksi tahun' : '' }}</a>
      <button class="btn" type="submit"><x-ti n="check"/>Simpan kalender</button>
    </div>
  </div>
</form>

<details class="card" id="ty-awal">
  <summary class="ty-h" style="cursor:pointer"><x-ti n="settings"/><b>Awal tahun ajaran{{ $canSetYear ? ' & koreksi tahun' : '' }}</b></summary>
  <form method="post" action="{{ route('portal.year.period') }}" class="form-grid" style="margin-top:8px">@csrf
    <div><label for="ysd">Tahun ajaran mulai tanggal</label>
      <div class="ty-row" style="flex-wrap:nowrap"><select id="ysd" name="year_start_day" aria-label="Tanggal" style="width:80px">@for ($d = 1; $d <= 28; $d++)<option value="{{ $d }}" @selected($d === $ysd)>{{ $d }}</option>@endfor</select>
      <select name="year_start_month" aria-label="Bulan">@foreach ($months as $i => $m)<option value="{{ $i + 1 }}" @selected($i + 1 === $ysm)>{{ $m }}</option>@endforeach</select></div>
      <span class="ket mu">Dipakai untuk rekap kehadiran per tahun & surat keterangan. Kalender semester harus berada di dalam rentang tahun ajaran.</span></div>
    @if ($canSetYear)
      <div><label for="cay">Tahun ajaran berjalan</label><input id="cay" name="academic_year" value="{{ $year }}" placeholder="2026/2027" maxlength="9">
        <span class="mu">Koreksi hanya bisa sebelum pernah Tutup Tahun Ajaran.</span></div>
    @endif
    <div><button class="btn o" type="submit">Simpan</button></div>
  </form>
  @if (count($years))
    <p style="margin-top:10px">Arsip per tahun:
      @foreach ($years as $y)<a class="pl" href="{{ route('portal.year.archive', str_replace('/', '-', $y)) }}" style="margin-right:6px">{{ $y }}</a>@endforeach</p>
  @endif
</details>

<div class="ty-two">
  <div class="card">
    <div class="ty-h"><x-ti n="refresh"/><b>Yang berubah saat Genap dimulai</b></div>
    <div class="ty-li"><x-ti n="chart-bar"/><span>Leger Rapor &amp; Daftar Nilai pindah ke Genap<small>Nilai Gasal tersimpan; bisa dikunci (hanya lihat) dan dibuka lagi bila ada perbaikan.</small></span></div>
    <div class="ty-li"><x-ti n="device-desktop"/><span>Nilai CBT baru tercatat ke Genap<small>Ujian yang masih berjalan tetap bisa diselesaikan.</small></span></div>
    <div class="ty-li"><x-ti n="clipboard-text"/><span>Rekap kehadiran &amp; jurnal dihitung per semester<small>Rentang Gasal mengikuti tanggal kalender di atas.</small></span></div>
    <div class="ty-li"><x-ti n="calendar-week"/><span>Jadwal KBM: tetap atau diarsipkan<small>Dipilih saat pergantian. Jadwal arsip bisa diunduh di Arsip per tahun.</small></span></div>
  </div>
  <div class="card">
    <div class="ty-h"><x-ti n="circle-check" style="color:var(--ok)"/><b>Yang tidak berubah</b></div>
    <div class="ty-li"><x-ti n="users" style="color:var(--ok)"/><span>Siswa, kelas, rombel, dan wali kelas<small>Naik kelas &amp; kelulusan hanya lewat Tutup Tahun Ajaran.</small></span></div>
    <div class="ty-li"><x-ti n="receipt" style="color:var(--ok)"/><span>Kas kelas &amp; pengurus kelas<small>Buku kas berlanjut dalam satu tahun ajaran.</small></span></div>
    <div class="ty-li"><x-ti n="users-group" style="color:var(--ok)"/><span>Anggota ekstrakurikuler<small>Keanggotaan ekskul berlaku satu tahun ajaran.</small></span></div>
    <div class="ty-li"><x-ti n="key" style="color:var(--ok)"/><span>Akun guru, siswa, dan HP terdaftar</span></div>
  </div>
</div>
<script @nonce>
(() => {
  const f = document.getElementById('ty-cal'); if (!f) return;
  const HARI = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'], tbl = f.querySelector('.ty-cal');
  const P = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
  const ta = P(tbl.dataset.ta), tb = P(tbl.dataset.tb);
  const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const dmy = (d) => `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${d.getFullYear()}`;
  const wd = (a, b) => { let n = 0; for (let d = new Date(a); d <= b; d.setDate(d.getDate() + 1)) { const w = d.getDay(); if (w && w < 6) n++; } return n; };
  const read = (k) => { const b = f.querySelector(`[data-k="${k}"]`), v = (p) => +b.querySelector(`[name$="[${p}]"]`).value;
    const y = v('y'), m = v('m') - 1, d = v('d'); const dt = new Date(y, m, d); return dt.getMonth() === m ? dt : null; };
  const L = { gasal_start: 'Awal Gasal', gasal_end: 'Akhir Gasal', genap_start: 'Awal Genap', genap_end: 'Akhir Genap' };
  const draw = () => {
    const v = {}, bad = new Set(), msg = [];
    for (const k in L) { v[k] = read(k); const el = f.querySelector(`[data-f="${k}"]`);
      if (!v[k]) { bad.add(k); msg.push(`${L[k]}: tanggal tidak ada di kalender.`); el.textContent = '–'; continue; }
      el.textContent = `${HARI[v[k].getDay()]}, ${dmy(v[k])}`;
      if (v[k] < ta || v[k] > tb) { bad.add(k); msg.push(`${L[k]} (${dmy(v[k])}) di luar tahun ajaran (${dmy(ta)}–${dmy(tb)}).`); } }
    if (v.gasal_start && v.gasal_end && v.gasal_end <= v.gasal_start) { bad.add('gasal_end'); msg.push('Akhir Gasal harus setelah awal Gasal.'); }
    if (v.genap_start && v.genap_end && v.genap_end <= v.genap_start) { bad.add('genap_end'); msg.push('Akhir Genap harus setelah awal Genap.'); }
    if (v.gasal_end && v.genap_start && v.genap_start <= v.gasal_end) { bad.add('genap_start'); msg.push('Awal Genap harus setelah akhir Gasal.'); }
    f.querySelectorAll('.ty-date').forEach((b) => b.classList.toggle('bad', bad.has(b.dataset.k)));
    ['gasal', 'genap'].forEach((s) => { const a = v[s + '_start'], b = v[s + '_end'], el = f.querySelector(`[data-dur="${s}"]`);
      el.innerHTML = a && b && b > a ? `<b>${Math.round((b - a) / 6048e5)} minggu</b><span class="mu">${wd(a, b)} hari efektif</span>` : '<span class="mu">–</span>'; });
    let ok = '';
    if (!msg.length) { const gap = Math.round((v.genap_start - v.gasal_end) / 864e5) - 1;
      ok = gap > 0 ? `Kalender valid. Libur antarsemester ${gap} hari.` : 'Kalender valid. Genap langsung menyambung setelah Gasal.'; }
    const box = document.getElementById('ty-calmsg');
    box.innerHTML = ''; (msg.length ? msg.map((m) => ['er', m]) : [['ok', ok]]).forEach(([t, m]) => { const d = document.createElement('div'); d.className = 'ty-msg ' + t; d.textContent = m; box.append(d); });
    f.querySelector('button[type=submit]').disabled = msg.length > 0;
  };
  f.addEventListener('change', draw); draw();
  document.querySelectorAll('[data-open]').forEach((a) => a.addEventListener('click', () => { const d = document.getElementById(a.dataset.open); if (d) d.open = true; }));
})();
</script>
@endif

@if ($tab === 'tutup')
@if ($semester === 'Gasal')<div class="alert wr">Periode masih semester Gasal. Biasanya tahun ajaran ditutup setelah semester Genap berakhir{{ $cal ? ' ('.$fmt($cal['genap_end']).')' : '' }}.</div>@endif
@php $last = $history->first(); @endphp
@if ($last && ! $last->undone_at && $last->to_year === $p['from'])
  <div class="card">
    <b>Langkah berikutnya untuk tahun ajaran {{ $p['from'] }}</b>
    <div class="steps" style="margin-top:8px">
      <a class="step" href="{{ route('portal.imports') }}" style="text-decoration:none;color:inherit"><span class="grow">1. Impor siswa baru tingkat {{ $school->grades()[0] }}<span class="mu" style="display:block">Pilih <b>Tambah &amp; perbarui</b> (bukan Ganti data lama) agar kakak kelas tidak ikut nonaktif.</span></span><span>→</span></a>
      <a class="step" href="{{ route('portal.imports') }}" style="text-decoration:none;color:inherit"><span class="grow">2. Cetak kartu aktivasi siswa baru<span class="mu" style="display:block">Tombol "Kartu aktivasi" di hasil impor.</span></span><span>→</span></a>
      @php $lo = $last->summary['options'] ?? []; @endphp
      <a class="step" href="{{ route('portal.classrooms') }}" style="text-decoration:none;color:inherit"><span class="grow">3. {{ ($lo['homeroom'] ?? 'tetap') === 'ikut' ? 'Isi wali kelas yang kosong (tingkat awal)' : 'Atur wali kelas tahun ini' }}<span class="mu" style="display:block">Kelas & Rombel.{{ ($lo['roles'] ?? 'reset') === 'reset' ? ' Lalu minta wali kelas memilih pengurus kelas baru (ketua, bendahara) di Struktur Kelas.' : '' }}</span></span><span>→</span></a>
      @if (($lo['schedules'] ?? 'tetap') === 'arsip')
        <a class="step" href="{{ route('portal.imports') }}" style="text-decoration:none;color:inherit"><span class="grow">4. Impor jadwal KBM tahun {{ $p['from'] }}<span class="mu" style="display:block">Jadwal lama sudah diarsipkan dan dikosongkan.</span></span><span>→</span></a>
      @else
        <a class="step" href="{{ route('portal.imports') }}" style="text-decoration:none;color:inherit"><span class="grow">4. Periksa jadwal KBM<span class="mu" style="display:block">Jadwal lama masih dipakai. Impor ulang bila mapel atau guru berubah.</span></span><span>→</span></a>
      @endif
      <a class="step" href="{{ route('portal.share') }}" style="text-decoration:none;color:inherit"><span class="grow">5. Bagikan aplikasi ke siswa & orang tua baru</span><span>→</span></a>
    </div>
  </div>
@endif
@if ($p['already'])
  <div class="alert ok">{{ $p['already_message'] ?? 'Tahun ajaran '.$p['from'].' sudah ditutup.' }} Lihat riwayat di bawah.</div>
@elseif (! $cls->count())
  <div class="alert wr">Belum ada kelas. Buat kelas dulu di <a href="{{ route('portal.classrooms') }}">Kelas & Rombel</a>.</div>
@else
<form class="card" method="post" action="{{ route('portal.year.close') }}">
  @csrf
  <b>Tutup tahun ajaran {{ $p['from'] }} → {{ $p['to'] }}</b>
  <p class="ket mu" style="margin:4px 0 10px">Periksa kelas tujuan tiap kelas. Bawaan: tingkat berikutnya dengan rombel yang sama (7A → 8A); tingkat akhir → Lulus. Buka daftar siswa untuk mencentang yang <b>tinggal kelas</b>.
    @if (now()->month >= 1 && now()->month <= 4)<br><span class="pl wr">Perhatian: sekarang masih semester genap berjalan. Biasanya tahun ajaran ditutup Juni–Juli.</span>@endif</p>
  <div class="sc">
    <table>
      <tr><th>Kelas sekarang</th><th>Siswa aktif</th><th>Tahun {{ $p['to'] }} menjadi</th><th>Tinggal kelas</th></tr>
      @foreach ($cls as $c)
        <tr>
          <td><b>{{ $c['name'] }}</b> <span class="mu">tingkat {{ $c['grade'] ?? '?' }}</span></td>
          <td>{{ count($c['students']) }}</td>
          <td><select name="mapping[{{ $c['id'] }}]" aria-label="Tujuan {{ $c['name'] }}">
            <option value="lulus" @selected($c['target'] === 'lulus')>🎓 Lulus</option>
            <option value="tetap" @selected($c['target'] === 'tetap')>Tetap di {{ $c['name'] }}</option>
            @foreach ($classrooms as $t)@if ($t->id !== $c['id'])<option value="{{ $t->id }}" @selected($c['target'] === $t->id)>Naik ke {{ $t->name }}</option>@endif @endforeach
          </select></td>
          <td>@if (count($c['students']))<details><summary class="linkbtn">Pilih siswa</summary>
            @foreach ($c['students'] as $s)<label class="check" style="margin:4px 0"><input type="checkbox" name="repeaters[]" value="{{ $s['id'] }}"> {{ $s['name'] }} <span class="mu">{{ $s['nis'] }}</span></label>@endforeach
          </details>@else<span class="mu">-</span>@endif</td>
        </tr>
      @endforeach
    </table>
  </div>
  @if ($p['unassigned'])<p class="mu">{{ $p['unassigned'] }} siswa aktif belum punya kelas: tidak diubah.</p>@endif
  @php $cashTotal = collect($p['cash'])->sum('balance'); @endphp
  <fieldset class="card" style="margin-top:12px;border:1px solid var(--bd,#e5e7eb)">
    <legend><b>Yang ikut diproses</b></legend>
    <div class="form-grid">
      <div><label for="o-roles">Pengurus kelas ({{ $p['roles'] }} siswa menjabat)</label>
        <select id="o-roles" name="options[roles]"><option value="reset">Kosongkan, dipilih ulang wali kelas</option><option value="keep">Tetap menjabat di kelas barunya</option></select></div>
      <div><label for="o-home">Wali kelas</label>
        <select id="o-home" name="options[homeroom]"><option value="tetap">Tetap di kelasnya (diatur ulang manual)</option><option value="ikut">Ikut naik bersama siswanya</option></select>
        <span class="ket mu">Ikut naik: wali kelas tingkat akhir lepas, kelas tingkat awal dikosongkan.</span></div>
      <div><label for="o-sch">Jadwal KBM ({{ $p['schedules'] }} baris)</label>
        <select id="o-sch" name="options[schedules]"><option value="tetap">Tetap dipakai</option><option value="arsip">Arsipkan lalu kosongkan (impor jadwal baru)</option></select></div>
      <div><label for="o-cash">Kas kelas (saldo total Rp{{ number_format($cashTotal, 0, ',', '.') }})</label>
        <select id="o-cash" name="options[cash]"><option value="bawa">Saldo ikut ke kelas baru siswanya</option><option value="arsip">Arsipkan, buku kas mulai dari nol</option></select>
        <span class="ket mu">Saldo kelas yang lulus diarsipkan. Riwayat kas lama tetap bisa dilihat di arsip tahun ini.</span></div>
    </div>
    <p class="ket mu" style="margin-top:8px">Periode otomatis berganti ke <b>semester Gasal {{ $p['to'] }}</b>. Semua pilihan ikut kembali bila penutupan dibatalkan.</p>
  </fieldset>
  <div class="alert wr" style="margin-top:12px">Siswa yang lulus: akun berubah menjadi <b>alumni (hanya lihat rekap) selama {{ \App\Models\Student::ALUMNI_DAYS }} hari</b>, lalu nonaktif otomatis. Kuota paket langsung longgar. Bisa dibatalkan dalam {{ \App\Models\AcademicYearClosure::UNDO_DAYS }} hari.</div>
  <div class="form-grid">
    <div><label for="confirm">{{ $twoFactor ? 'Kode 2FA (aplikasi authenticator)' : 'Ketik TUTUP untuk konfirmasi' }}</label>
      <input id="confirm" name="confirm" required autocomplete="one-time-code" inputmode="{{ $twoFactor ? 'numeric' : 'text' }}" maxlength="20"></div>
  </div>
  <button class="btn" type="submit" style="margin-top:12px" data-confirm="Tutup tahun ajaran {{ $p['from'] }} untuk {{ $total }} siswa aktif?">Tutup tahun ajaran</button>
</form>
@endif

@endif

@if ($tab === 'riwayat')
<div class="card">
  <b>Pergantian semester</b>
  <div class="sc" style="margin-top:8px">
    <table>
      <tr><th>Waktu</th><th>Tahun</th><th>Periode</th><th>Pilihan</th><th>Oleh</th><th></th></tr>
      @forelse ($switches as $sw)
        <tr>
          <td>{{ $sw->created_at->timezone($school->timezone)->translatedFormat('j M Y H.i') }}</td>
          <td>{{ $sw->academic_year }}</td>
          <td>{{ $sw->from_semester }} → {{ $sw->to_semester }} <span class="mu">mulai {{ $sw->effective_date->format('d/m/Y') }}</span></td>
          <td class="mu">{{ \App\Services\Lifecycle\SemesterChange::optionText($sw->options ?? []) }}</td>
          <td>{{ $sw->automatic ? 'Sistem (otomatis)' : ($sw->creator?->name ?? '-') }}</td>
          <td style="white-space:nowrap">
            @if ($sw->undone_at)<span class="pl mu">Dibatalkan</span>
            @elseif ($sw->canUndo() && $lastSwitch?->id === $sw->id && $gen)
              <form method="post" action="{{ route('portal.year.semester.undo', $sw) }}" class="ty-row">@csrf
                <input name="confirm" required maxlength="20" placeholder="{{ $twoFactor ? 'Kode 2FA' : 'Ketik GENAP' }}" style="width:120px" aria-label="Konfirmasi batal">
                <button class="linkbtn" type="submit" data-confirm="Batalkan pergantian ke semester Genap {{ $sw->academic_year }}? Periode kembali Gasal.">Batalkan</button></form>
              <span class="mu">sampai {{ $sw->undoUntil()->timezone($school->timezone)->translatedFormat('j M Y') }}</span>
            @endif
          </td>
        </tr>
      @empty
        <tr><td colspan="6" class="mu">Belum pernah berganti semester lewat menu ini.</td></tr>
      @endforelse
    </table>
  </div>
</div>
<div class="card">
  <b>Log periode</b> <span class="mu">kalender, jadwal pergantian, kunci nilai, tutup tahun</span>
  <div class="sc" style="margin-top:8px">
    <table>
      <tr><th>Waktu</th><th>Kejadian</th><th>Oleh</th></tr>
      @forelse ($termLog as $l)
        <tr><td style="white-space:nowrap">{{ $l->created_at->timezone($school->timezone)->translatedFormat('j M Y H.i') }}</td><td style="white-space:normal;min-width:280px">{{ $l->description }}</td><td>{{ $l->actor_name ?? '-' }}</td></tr>
      @empty
        <tr><td colspan="3" class="mu">Belum ada catatan.</td></tr>
      @endforelse
    </table>
  </div>
</div>
<div class="card">
  <b>Riwayat tutup tahun ajaran</b>
  <div class="sc" style="margin-top:8px">
    <table>
      <tr><th>Waktu</th><th>Tahun</th><th>Naik</th><th>Tinggal</th><th>Lulus</th><th>Oleh</th><th></th></tr>
      @forelse ($history as $h)
        <tr>
          <td>{{ $h->created_at->timezone($school->timezone)->translatedFormat('j M Y H:i') }}</td>
          <td>{{ $h->from_year }} → {{ $h->to_year }}</td>
          <td>{{ $h->summary['naik'] ?? 0 }}</td><td>{{ $h->summary['tinggal'] ?? 0 }}</td><td>{{ $h->summary['lulus'] ?? 0 }}</td>
          <td>{{ $h->creator?->name ?? '-' }}</td>
          <td><a class="linkbtn" href="{{ route('portal.year.archive', str_replace('/', '-', $h->from_year)) }}">Lihat arsip</a> · <a class="linkbtn" href="{{ route('portal.year.export', $h) }}">Unduh CSV</a>
            @if ($h->undone_at)<span class="pl mu">Dibatalkan</span>
            @elseif ($h->canUndo() && $loop->first)
              <form method="post" action="{{ route('portal.year.undo', $h) }}" class="row" style="gap:6px">@csrf
                <input name="confirm" required maxlength="20" placeholder="{{ $twoFactor ? 'Kode 2FA' : 'Ketik TUTUP' }}" style="width:110px" aria-label="Konfirmasi batal">
                <button class="linkbtn" type="submit" data-confirm="Batalkan penutupan {{ $h->from_year }}?">Batalkan</button></form>
            @endif</td>
        </tr>
      @empty
        <tr><td colspan="7" class="mu">Belum pernah ditutup lewat MyPresence.</td></tr>
      @endforelse
    </table>
  </div>
</div>
@endif
@endsection
