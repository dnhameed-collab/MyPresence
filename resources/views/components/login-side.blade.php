@props(['app' => 'admin', 'school' => null])
{{-- Panel kiri layar masuk (desktop ≥ 960px). Di HP disembunyikan CSS. --}}
@php
    $sides = [
        'admin' => ['shield-lock', 'Portal Admin Sekolah', 'Kelola sekolah dalam <em>satu layar</em>', 'Presensi, jadwal, jurnal, hingga rapor tercatat rapi dan otomatis, siap dipantau kapan saja.',
            [['qrcode', 'Presensi QR real-time', 'Kehadiran siswa & guru terpantau saat itu juga'], ['calendar-week', 'Jadwal & jurnal mengajar', 'Setiap jam pelajaran terdokumentasi'], ['chart-bar', 'Rekap & leger rapor', 'Laporan siap unduh tanpa input ulang']]],
        'panel' => ['dashboard', 'Panel Super-Admin', 'Pusat kendali <em>MyPresence</em>', 'Kelola sekolah klien, tagihan, keuangan, dan operasional platform dari satu tempat.',
            [['building-community', 'Sekolah & paket', 'Provisioning, kuota, dan status langganan'], ['receipt', 'Tagihan & keuangan', 'Invoice, mutasi bank, dan buku kas'], ['heartbeat', 'Operasional', 'Kesehatan server, antrean, dan cadangan']]],
    ];
    [$icon, $pill, $title, $lede, $items] = $sides[$app] ?? $sides['admin'];
    $logo = $school ? app(\App\Tenancy\TenantFiles::class)->url($school->logo_path, 120) : null;
@endphp
<aside class="lside">
  @if ($logo)<span class="ls-logo school"><img src="{{ $logo }}" alt="Logo {{ $school->name }}"></span>@else<span class="ls-logo"><img src="{{ asset('img/logo-vertical.svg') }}" alt="ParamaEdu.Tech" width="584" height="308"></span>@endif
  <div class="ls-body">
    <span class="ls-pill"><x-ti :n="$icon" /> {{ $pill }}</span>
    <h2>{!! $title !!}</h2>
    <p class="lede">{{ $lede }}</p>
    <ul class="ls-feat">
      @foreach ($items as [$i, $b, $t])<li><span class="fi"><x-ti :n="$i" /></span><div><b>{{ $b }}</b><small>{{ $t }}</small></div></li>@endforeach
    </ul>
  </div>
  <p class="ls-foot"><x-ti n="shield-lock" /> Data sekolah terenkripsi &amp; aman · ParamaEdu.Tech</p>
</aside>
