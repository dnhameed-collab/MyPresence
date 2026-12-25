@php
    $st = $sheet['structure']; $set = $sheet['settings'];
    [$sem, $year] = [$set['semester'], $set['year']];
    $promo = $sheet['promotion'] ?? null; // hanya terisi di semester genap (bukan tingkat akhir)
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rapor {{ $classroom->name }} · {{ $sem }} {{ $year }} — {{ $school->name }}</title>
<link rel="icon" href="/img/logo.png">
<style>
@font-face{font-family:Poppins;src:url(/fonts/poppins-latin-400.woff) format('woff');font-weight:400}
@font-face{font-family:Poppins;src:url(/fonts/poppins-latin-600.woff) format('woff');font-weight:600}
@font-face{font-family:Poppins;src:url(/fonts/poppins-latin-700.woff) format('woff');font-weight:700}
*{box-sizing:border-box;margin:0}
body{font-family:Poppins,system-ui,sans-serif;color:#10213F;background:#EEF3FA;font-size:12.5px;line-height:1.45;-webkit-text-size-adjust:100%;text-size-adjust:100%}
.bar{max-width:820px;margin:16px auto;padding:0 16px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center}
.bar button{font:inherit;font-weight:600;background:#0B63E5;color:#fff;border:0;border-radius:8px;padding:9px 16px;cursor:pointer}
.page{max-width:820px;margin:0 auto 24px;background:#fff;padding:36px 40px;border-radius:12px;box-shadow:0 8px 30px #0757c914}
h1{text-align:center;font-size:16px;letter-spacing:.5px}h1 small{display:block;font-size:13px;font-weight:600}
.id{display:grid;grid-template-columns:1fr 1fr;gap:2px 24px;margin:18px 0}
.id div{display:grid;grid-template-columns:150px 10px 1fr}
table{width:100%;border-collapse:collapse;margin-top:6px}
th,td{border:1px solid #9AAAC4;padding:6px 8px;vertical-align:top;text-align:left}
th{background:#EEF3FA;font-size:11.5px}
td.c{text-align:center;white-space:nowrap}td.grp{background:#F7F9FD;font-weight:600}
.sec{margin-top:14px;font-weight:600}
.ttd{margin-top:22px;page-break-inside:avoid}
.ttd-row{display:flex;justify-content:space-between;align-items:flex-start}
.ttd-row>div{width:44%}.ttd-sg{text-align:center}
.ttd .sp{height:60px}.ttd .nm{text-decoration:underline}
.kep{border:1.5px solid #10213F;margin-bottom:12px}
.kep-h{text-align:center;font-weight:600;border-bottom:1px solid #10213F;padding:3px 8px}
.kep-b{padding:4px 8px}.kep-t{font-weight:600;border-top:1px solid #10213F;padding:4px 8px}.kep-t s{font-weight:400}
.ks{text-align:center;margin-top:14px}
.mu{color:#5B6E8F}
.box{border:1px solid #9AAAC4;padding:6px 8px}
.two{display:grid;grid-template-columns:1fr 1.4fr;gap:12px;margin-top:14px;align-items:start}.two table{margin-top:0}
.ringkas{display:flex;justify-content:space-between;align-items:flex-end;gap:6mm;padding-bottom:2.5mm;border-bottom:2px solid #10213F;margin-bottom:4mm}
.ringkas>:last-child{text-align:right;flex:none}.ringkas-nm{font-size:14px;font-weight:600}
table.tetap{table-layout:fixed}table.tetap td{overflow-wrap:anywhere}
/* Tampilan per lembar A4, disusun /js/rapor-cetak.js. Tanpa JS halaman tetap bisa dicetak seperti biasa (.page). */
.lembar{width:210mm;height:296.5mm;margin:0 auto 24px;padding:6mm 8mm 5mm;background:#fff;display:flex;flex-direction:column;box-shadow:0 8px 30px #0757c914}
.lembar .isi{flex:1 1 0;min-height:0}.lembar .kaki{height:4mm;text-align:right;line-height:4mm;font-size:10px}
.lembar.meluber{height:auto;min-height:296.5mm}.lembar.meluber .isi{flex:1 0 auto}
.lembar .isi>:first-child{margin-top:0!important}
/* Mode rapat: target 2 lembar per siswa. --f (ukuran huruf) dipilih rapor-cetak.js per siswa. */
.lembar{font-size:var(--f,12px);line-height:1.3}
.lembar th,.lembar td{padding:.22em .5em}.lembar th{font-size:.95em}
.lembar .ringkas{padding-bottom:1mm;margin-bottom:2mm}.lembar .ringkas-nm{font-size:1.1em}
.lembar h1{font-size:1.2em;line-height:1.2}.lembar h1 small{font-size:.85em}
.lembar .id{grid-template-columns:1.5fr 1fr;gap:0 1.5em;margin:.5em 0}.lembar .id div{grid-template-columns:10.5em .8em 1fr}
.lembar .isi>table,.lembar .isi>.two{margin-top:.6em!important}.lembar .two{gap:.7em}
.lembar .nilai th:nth-child(1){width:2.6em!important}.lembar .nilai th:nth-child(2){width:23%!important}.lembar .nilai th:nth-child(3){width:4em!important}
.lembar .two td[style]{height:5.2em!important}.lembar .tanggapan td{height:9mm!important}
.lembar .ttd{margin-top:.7em}.lembar .ttd .sp{height:12mm}.lembar .kep{margin-bottom:.5em}.lembar .kep-h,.lembar .kep-b,.lembar .kep-t{padding:.15em .6em}.lembar .ks{margin-top:.3em}
@media screen{#rapor.siap{zoom:var(--skala,1)}}
@media print{.lembar{margin:0;box-shadow:none;break-after:page}.lembar.akhir{break-after:auto}.ringkas,th,td{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
@media print{body{background:#fff}.bar{display:none}.page{box-shadow:none;border-radius:0;margin:0;max-width:none;padding:0 4mm;page-break-after:always}.page:last-child{page-break-after:auto}@page{size:A4;margin:12mm}}
@media(max-width:640px){.page .ttd-row>div{width:48%}.page .two{grid-template-columns:1fr}.page{padding:20px 16px}.page .id{grid-template-columns:1fr}.page .id div{grid-template-columns:120px 10px 1fr}}
</style>
<script src="/js/csp-actions.js?v=1" defer></script>
<script src="/js/rapor-cetak.js?v={{ @filemtime(public_path('js/rapor-cetak.js')) ?: 1 }}" defer></script></head>
<body>
<div class="bar"><div><b>Rapor {{ $classroom->name }}</b> · Semester {{ $sem }} {{ $year }} · {{ $rows->count() }} siswa</div><button type="button" data-action="print">🖨️ Cetak / Simpan PDF</button></div>
<main id="rapor">
@foreach ($rows as $r)
  @php $s = $r['student']; $nm = $s['name']; @endphp
  <div class="page">
    {{-- Header ringkas untuk lembar ke-2 dst., disalin oleh rapor-cetak.js. --}}
    <template><header class="ringkas">
      <div><div class="ringkas-nm">{{ $nm }}</div><div>NISN {{ $s['nisn'] ?: ($s['nis'] ?: '-') }} · Kelas {{ $classroom->name }}</div></div>
      <div><div>Rapor {{ $school->name }}</div><div>{{ $sem }} {{ $year }} · <b data-halaman></b></div></div>
    </header></template>
    <h1>LAPORAN HASIL BELAJAR<small>(RAPOR)</small></h1>
    <div class="id">
      <div><span>Nama Peserta Didik</span><span>:</span><b>{{ $nm }}</b></div>
      <div><span>Kelas</span><span>:</span><span>{{ $classroom->name }}</span></div>
      <div><span>NISN</span><span>:</span><span>{{ $s['nisn'] ?: ($s['nis'] ?: '-') }}</span></div>
      <div><span>Fase</span><span>:</span><span>{{ $phase }}</span></div>
      <div><span>Sekolah</span><span>:</span><span>{{ $school->name }}</span></div>
      <div><span>Semester</span><span>:</span><span>{{ $sem }}</span></div>
      <div><span>Alamat</span><span>:</span><span>{{ $school->address ?: '-' }}</span></div>
      <div><span>Tahun Pelajaran</span><span>:</span><span>{{ $year }}</span></div>
    </div>
    <table class="tetap nilai" data-pecah>
      <thead><tr><th style="width:34px">No</th><th style="width:30%">Muatan Pelajaran</th><th style="width:70px">Nilai Akhir</th><th>Capaian Kompetensi</th></tr></thead>
      <tbody>
      @php $no = 0; @endphp
      @foreach ($sheet['groups'] as $gi => $grp)
        <tr class="judul"><td colspan="4" class="grp">{{ chr(65 + $gi) }}. {{ mb_strtoupper($grp['label']) }}</td></tr>
        @foreach ($grp['subjects'] as $j)
          @php $v = $r['scores'][$j]; $no++; @endphp
          <tr><td class="c">{{ $no }}</td><td>{{ $st['subjects'][$j]['name'] }}</td><td class="c"><b>{{ $v === null ? '-' : rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') }}</b></td>
            <td>{!! collect($r['descriptions'][$j])->map(fn ($t) => e($t))->implode('<br>') !!}</td></tr>
        @endforeach
      @endforeach
      </tbody>
    </table>
    {{-- Kokurikuler (gasal & genap, semua tingkat): nilai angka + deskripsi otomatis. --}}
    <table style="margin-top:14px">
      <tr><th>Kokurikuler</th><th style="width:70px;text-align:center">Nilai</th></tr>
      <tr><td>{{ $r['co_text'] !== '' ? $r['co_text'] : '-' }}</td><td class="c"><b>{{ $r['co_score'] === null ? ($r['co_predicate'] ?: '-') : rtrim(rtrim(number_format($r['co_score'], 2, ',', ''), '0'), ',') }}</b></td></tr>
    </table>
    <table class="tetap" data-pecah style="margin-top:14px">
      <thead><tr><th style="width:34px">No</th><th style="width:30%">Ekstrakurikuler</th><th>Keterangan</th></tr></thead>
      <tbody>
      @forelse ($r['extras_text'] as $k => $x)
        <tr><td class="c">{{ $k + 1 }}</td><td>{{ $x['name'] }}</td><td>{{ $x['text'] }}</td></tr>
      @empty
        <tr><td class="c">1</td><td>-</td><td>-</td></tr>
      @endforelse
      </tbody>
    </table>
    <div class="two">
      <table><tr><th colspan="2">Ketidakhadiran</th></tr>
        <tr><td>Sakit</td><td class="c">{{ $r['absences'][0] }} hari</td></tr><tr><td>Izin</td><td class="c">{{ $r['absences'][1] }} hari</td></tr><tr><td>Tanpa Keterangan</td><td class="c">{{ $r['absences'][2] }} hari</td></tr></table>
      <table><tr><th>Catatan Wali Kelas</th></tr><tr><td style="height:84px">{{ $r['note'] !== '' ? $r['note'] : '' }}</td></tr></table>
    </div>
    <table class="tanggapan" style="margin-top:14px"><tr><th>Tanggapan Orang Tua/Wali Murid</th></tr><tr><td style="height:56px"></td></tr></table>
    {{-- Tanda tangan (gasal & genap sama): Orang Tua kiri, Wali Kelas kanan, Kepala Sekolah tengah bawah.
         Semester genap: kotak Keputusan naik/tinggal kelas di atas tanda tangan Wali Kelas. --}}
    <div class="ttd">
      @if ($promo)
        @php [$naik, $tinggal] = $promo['final'] ? ['Lulus', 'Tidak Lulus'] : ['Naik ke Kelas '.$promo['to'], 'Tinggal di Kelas '.$promo['from']]; @endphp
        <div class="ttd-row"><div></div>
          <div class="kep">
            <div class="kep-h">Keputusan</div>
            <div class="kep-b">Berdasarkan hasil yang dicapai Semester 1 dan 2<br>peserta didik ditetapkan :</div>
            <div class="kep-t">
              @if ($r['promotion'] === 'tinggal') <s>{{ $naik }}</s> / {{ $tinggal }} @else {{ $naik }} / <s>{{ $tinggal }}</s> @endif
            </div>
          </div>
        </div>
      @endif
      <div class="ttd-row">
        <div class="ttd-sg"><br>Orang Tua/ Wali<div class="sp"></div>………………………………</div>
        <div class="ttd-sg">{{ $set['city'] ?: '…………' }}, {{ ($set['report_date'] ?? '') !== '' ? $set['report_date'] : $date }}<br>Wali Kelas<div class="sp"></div><b class="nm">{{ $homeroom ?: '…………………………' }}</b><br>NIK. {{ $homeroomNik ?: '-' }}</div>
      </div>
      <div class="ks">Mengetahui,<br>Kepala Sekolah<div class="sp"></div><b class="nm">{{ $set['principal_name'] ?: '…………………………' }}</b><br>NIP. {{ $set['principal_nip'] ?: '-' }}</div>
    </div>
  </div>
@endforeach
</main>
</body>
</html>
