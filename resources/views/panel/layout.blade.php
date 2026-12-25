@php $u = auth()->user(); @endphp
<!DOCTYPE html>
<html lang="id" data-portal="panel" data-theme="saas">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>@yield('title') · Panel Parama Tech — MyPresence</title>
<link rel="icon" href="{{ asset('img/icon-panel.png') }}">
@include('panel.pwa-head')
<script src="/js/csp-actions.js?v=1" defer></script>
<script src="/js/shell.js?v=1" defer></script></head>
<body>
<input type="checkbox" id="nav" hidden>
@php
    $ini = collect(preg_split('/\s+/', trim($u->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('') ?: 'SA';
    $uph = \App\Http\Controllers\Panel\ProfileController::photoUrl($u);
    $av = $uph ? '<img class="av av-img" src="'.e($uph).'" alt="" width="32" height="32">' : '<span class="av" aria-hidden="true">'.e($ini).'</span>';
    $proofN = \App\Services\Billing\BillingService::invoices()->where('status', 'unpaid')->whereNotNull('transfer_proof_at')->count();
@endphp
<div class="app">
  <label for="nav" class="scrim" aria-hidden="true"></label>
  <nav class="side" aria-label="Menu panel">
    <div class="side-head"><a class="sb-brand" href="{{ route('panel.schools') }}" aria-label="Beranda panel"><span class="sb-logo"><img src="{{ asset('img/logo-mark.svg') }}" alt=""></span><span class="sb-name"><b>MyPresence</b><small>Panel Super-Admin</small></span></a></div>
    <div class="side-nav">
      <div class="grp">Klien</div>
      <a class="nv {{ request()->routeIs('panel.schools') || request()->routeIs('panel.schools.show') ? 'on' : '' }}" href="{{ route('panel.schools') }}"><x-ti n="building-community" class="ti ic"/>Sekolah</a>
      <a class="nv {{ request()->routeIs('panel.schools.create') ? 'on' : '' }}" href="{{ route('panel.schools.create') }}"><x-ti n="plus" class="ti ic"/>Buat sekolah</a>
      <a class="nv {{ request()->routeIs('panel.plans*') ? 'on' : '' }}" href="{{ route('panel.plans') }}"><x-ti n="credit-card" class="ti ic"/>Paket &amp; harga</a>
      <div class="grp">Bisnis</div>
      <a class="nv {{ request()->routeIs('panel.billing*') ? 'on' : '' }}" href="{{ route('panel.billing') }}"><x-ti n="receipt" class="ti ic"/>Tagihan @if ($proofN)<span class="pl wr">{{ $proofN }}</span>@endif</a>
      <a class="nv {{ request()->routeIs('panel.finance*') ? 'on' : '' }}" href="{{ route('panel.finance') }}"><x-ti n="chart-bar" class="ti ic"/>Keuangan</a>
      <a class="nv {{ request()->routeIs('panel.payroll*') ? 'on' : '' }}" href="{{ route('panel.payroll') }}"><x-ti n="users-group" class="ti ic"/>Penggajian</a>
      <div class="grp">Sistem</div>
      <a class="nv {{ request()->routeIs('panel.logs*') ? 'on' : '' }}" href="{{ route('panel.logs') }}"><x-ti n="history" class="ti ic"/>Log aktivitas</a>
      <a class="nv {{ request()->routeIs('panel.ops*') ? 'on' : '' }}" href="{{ route('panel.ops') }}"><x-ti n="heartbeat" class="ti ic"/>Operasional</a>
      <button class="nv" type="button" data-pwa-install hidden data-action="install"><x-ti n="download" class="ti ic"/>Pasang aplikasi</button>
    </div>
    <div class="side-foot">
      <details class="um um-side"><summary aria-label="Menu akun">{!! $av !!}<span class="um-id"><b>{{ $u->name }}</b><small>Super Admin</small></span><x-ti n="selector" class="ti um-chev"/></summary><div class="um-pop" role="menu">
        <div class="um-head"><b>{{ $u->name }}</b><span class="mu">Super Admin · Parama Tech</span></div>
        <a href="{{ route('panel.profile') }}" role="menuitem"><x-ti n="user" class="ti ic"/>Profil saya</a>
        <button type="button" data-theme-toggle role="menuitem"><x-ti n="contrast-2" class="ti ic"/>Ganti tema</button>
        <form method="post" action="{{ route('panel.logout') }}">@csrf<button type="submit" role="menuitem" data-act="logout"><x-ti n="logout" class="ti ic"/>Keluar</button></form></div></details>
    </div>
  </nav>
  <div class="main">
    <header class="top">
      <div class="top-l"><label for="nav" class="menu" aria-label="Buka atau tutup menu" title="Menu"><x-ti n="layout-sidebar"/></label><span class="sep" aria-hidden="true"></span>
        <nav class="crumb" aria-label="Lokasi halaman"><span class="c1">Panel</span><x-ti n="chevron-right" class="ti c-sep"/><b>@yield('title')</b></nav></div>
      <div class="top-r">
        <button type="button" class="ib" data-theme-toggle aria-label="Ganti tema" title="Tema"><x-ti n="moon" class="ti th-l"/><x-ti n="sun" class="ti th-d"/></button>
        <a class="ib" href="{{ route('panel.billing') }}" aria-label="Tagihan menunggu verifikasi{{ $proofN ? ': '.$proofN : '' }}" title="Bukti transfer menunggu"><x-ti n="bell"/>@if ($proofN)<span class="ib-n">{{ $proofN }}</span>@endif</a>
        <details class="um"><summary aria-label="Menu akun">{!! $av !!}</summary><div class="um-pop" role="menu">
          <div class="um-head"><b>{{ $u->name }}</b><span class="mu">Super Admin · Parama Tech</span></div>
          <a href="{{ route('panel.profile') }}" role="menuitem"><x-ti n="user" class="ti ic"/>Profil saya</a>
          <form method="post" action="{{ route('panel.logout') }}">@csrf<button type="submit" role="menuitem" data-act="logout"><x-ti n="logout" class="ti ic"/>Keluar</button></form></div></details>
      </div>
    </header>
    <main class="ct">
      @if (session('ok'))<div class="alert ok">{{ session('ok') }}</div>@endif
      @if (session('err'))<div class="alert wr">{{ session('err') }}</div>@endif
      @if ($errors->any())<div class="alert er">{{ $errors->first() }}</div>@endif
      @yield('content')
    </main>
  </div>
</div>
<script @nonce>/* Log: ingat buka/tutup per halaman */document.querySelectorAll('details.logbox[data-key]').forEach((d) => { const k = 'mp_log_' + d.dataset.key; try { if (!d.open && localStorage.getItem(k) === '1') d.open = true; } catch (_) {} d.addEventListener('toggle', () => { try { localStorage.setItem(k, d.open ? '1' : '0'); } catch (_) {} }); });</script>
</body>
</html>
