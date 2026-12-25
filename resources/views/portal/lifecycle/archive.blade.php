@extends('portal.layout')
@section('title', 'Arsip Tahun Ajaran '.$year)
@section('content')
<h2>Arsip Tahun Ajaran {{ $year }}</h2>
<p class="sub">{{ \Carbon\Carbon::parse($range[0])->translatedFormat('j F Y') }} s.d. {{ \Carbon\Carbon::parse($range[1])->translatedFormat('j F Y') }}{{ $current ? ' · tahun berjalan' : '' }}.
  <a href="{{ route('portal.year') }}">← Tahun Ajaran</a></p>
<p>@foreach ($years as $y)<a class="pl {{ $y === $year ? 'ok' : '' }}" href="{{ route('portal.year.archive', str_replace('/', '-', $y)) }}" style="margin-right:6px">{{ $y }}</a>@endforeach</p>

@php
  $label = ['naik' => 'Naik', 'tinggal' => 'Tinggal kelas', 'lulus' => 'Lulus', 'aktif' => 'Aktif', 'mutasi_masuk' => 'Mutasi masuk', 'mutasi_keluar' => 'Mutasi keluar', 'keluar' => 'Keluar', 'nonaktif' => 'Nonaktif'];
  $rp = fn ($n) => ($n < 0 ? '-' : '').'Rp'.number_format(abs($n), 0, ',', '.');
@endphp

<div class="card">
  <div class="row" style="align-items:center"><b class="grow">Siswa & kehadiran per kelas</b>
    @if ($closure)<a class="linkbtn" href="{{ route('portal.year.export', $closure) }}">Unduh CSV per siswa</a>@endif</div>
  <div class="sc" style="margin-top:8px">
    <table>
      <tr><th>Kelas {{ $year }}</th><th>Siswa</th><th>Status akhir</th><th>H</th><th>S</th><th>I</th><th>A</th><th>% hadir</th></tr>
      @forelse ($classes as $c)
        @php $tot = $c['H'] + $c['S'] + $c['I'] + $c['A']; @endphp
        <tr><td><b>{{ $c['name'] }}</b></td><td>{{ $c['students'] }}</td>
          <td class="mu">@foreach ($c['status'] as $st => $n){{ ($label[$st] ?? $st).' '.$n }}@if (! $loop->last), @endif @endforeach</td>
          <td>{{ $c['H'] }}</td><td>{{ $c['S'] }}</td><td>{{ $c['I'] }}</td><td>{{ $c['A'] }}</td>
          <td>{{ $tot ? round($c['H'] / $tot * 100, 1).'%' : '-' }}</td></tr>
      @empty
        <tr><td colspan="8" class="mu">Belum ada data siswa untuk tahun ini.</td></tr>
      @endforelse
    </table>
  </div>
</div>

<div class="card">
  <b>Daftar nilai (buku nilai guru)</b>
  @forelse ($books as $term => $list)
    <p style="margin:10px 0 4px"><b>{{ $term }}</b> <span class="mu">{{ $list->count() }} buku nilai</span></p>
    <div class="sc"><table>
      <tr><th>Kelas</th><th>Mapel</th><th>Guru</th><th>Siswa dinilai</th></tr>
      @foreach ($list->sortBy(fn ($b) => ($b->classroom?->name ?? '').'|'.$b->subject, SORT_NATURAL) as $b)
        <tr><td>{{ $b->classroom?->name ?? '-' }}</td><td>{{ $b->subject }}</td><td>{{ $b->teacher?->name ?? '-' }}</td><td>{{ $b->entries_count }}</td></tr>
      @endforeach
    </table></div>
  @empty
    <p class="mu" style="margin-top:6px">Belum ada buku nilai untuk {{ $year }}.</p>
  @endforelse
  <p class="ket mu" style="margin-top:8px">Nilai lengkap tetap bisa dibuka di Daftar Nilai dengan memilih periode {{ 'Gasal '.$year }} atau {{ 'Genap '.$year }}. Kelas di sini memakai nama kelas, bukan siswa yang sekarang ada di kelas itu.</p>
</div>

<div class="card">
  <b>Kas kelas {{ $year }}</b>
  <div class="sc" style="margin-top:8px"><table>
    <tr><th>Kelas</th><th>Masuk</th><th>Keluar</th><th>Saldo akhir</th></tr>
    @forelse ($cash as $c)
      <tr><td>{{ $c['name'] }}</td><td>{{ $rp($c['in']) }}</td><td>{{ $rp($c['out']) }}</td><td><b>{{ $rp($c['balance']) }}</b></td></tr>
    @empty
      <tr><td colspan="4" class="mu">Tidak ada catatan kas.</td></tr>
    @endforelse
  </table></div>
  @if ($closure && isset($closure->summary['cash']))
    <p class="ket mu" style="margin-top:8px">Saat Tutup Tahun Ajaran: {{ $rp($closure->summary['cash']['moved'] ?? 0) }} dipindah ke kelas baru siswanya, {{ $rp($closure->summary['cash']['archived'] ?? 0) }} tetap di arsip.</p>
  @endif
</div>

<div class="card">
  <b>Jadwal KBM</b>
  @if ($sched)
    <p style="margin-top:6px">{{ $sched->count }} baris jadwal diarsipkan pada {{ \Carbon\Carbon::parse($sched->created_at)->timezone($school->timezone)->translatedFormat('j F Y') }}.
      <a class="linkbtn" href="{{ route('portal.year.archive.schedule', str_replace('/', '-', $year)) }}">Unduh jadwal (CSV)</a></p>
  @else
    <p class="mu" style="margin-top:6px">{{ $current ? 'Jadwal tahun berjalan ada di menu Jadwal KBM.' : 'Jadwal tahun ini tidak diarsipkan (tetap dipakai pada tahun berikutnya).' }}</p>
  @endif
</div>
@endsection
