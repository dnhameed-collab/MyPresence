<!DOCTYPE html>
<html lang="id" data-theme="saas">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>@yield('title', 'MyPresence') — ParamaEdu.Tech</title>
<meta name="description" content="MyPresence: presensi QR, jadwal, jurnal, rapor, dan CBT untuk sekolah dalam satu portal. Oleh ParamaEdu.Tech.">
<link rel="icon" href="{{ asset('img/logo.png') }}">
<link rel="stylesheet" href="{{ asset('css/portal.css') }}?v=45">
<script @nonce>try{document.documentElement.dataset.theme=(localStorage.getItem('mp_theme')==='dark'?'dark':'saas')}catch(e){document.documentElement.dataset.theme='saas'}</script>
<script src="/js/csp-actions.js?v=1" defer></script>
<script src="/js/shell.js?v=1" defer></script></head>
<body class="lp">
<header class="lp-nav">
  <div class="lp-in lp-nav-in">
    <a class="lp-brand" href="{{ route('central.home') }}" aria-label="MyPresence, beranda"><span class="lp-mark"><img src="{{ asset('img/logo-mark.svg') }}" alt="" width="190" height="175"></span><span class="lp-word"><b>My<span>Presence</span></b><small>by ParamaEdu.Tech</small></span></a>
    <nav class="lp-links" aria-label="Bagian halaman">
      <a href="{{ route('central.home') }}#fitur">Fitur</a>
      <a href="{{ route('central.home') }}#aplikasi">Aplikasi</a>
      <a href="{{ route('central.home') }}#mulai">Cara mulai</a>
    </nav>
    <div class="lp-act">
      <button type="button" class="ib" data-theme-toggle aria-label="Ganti tema terang atau gelap" title="Tema terang/gelap"><x-ti n="moon" class="ti th-l"/><x-ti n="sun" class="ti th-d"/></button>
      <a class="btn o nf lp-in-btn" href="{{ route('central.code', 'app') }}">Masuk</a>
      <a class="btn nf" href="{{ route('central.register') }}">Daftar sekolah</a>
    </div>
  </div>
</header>
<main class="pub">
  @yield('content')
</main>
<footer class="lp-foot">
  <div class="lp-in lp-foot-in">
    <div class="lp-foot-brand">
      <a class="lp-brand" href="{{ route('central.home') }}"><span class="lp-mark"><img src="{{ asset('img/logo-mark.svg') }}" alt="" width="190" height="175"></span><span class="lp-word"><b>My<span>Presence</span></b><small>Solusi Digital untuk Sekolah Modern</small></span></a>
      <p class="mu">Presensi, jadwal, jurnal, rapor, dan ujian sekolah dalam satu portal yang aman.</p>
    </div>
    <div class="lp-foot-col"><b>Produk</b><a href="{{ route('central.home') }}#fitur">Fitur</a><a href="{{ route('central.home') }}#aplikasi">Aplikasi</a><a href="{{ route('central.register') }}">Daftar sekolah</a></div>
    <div class="lp-foot-col"><b>Masuk</b><a href="{{ route('central.code', 'admin') }}">Admin sekolah</a><a href="{{ route('central.code', 'guru') }}">Guru</a><a href="{{ route('central.code', 'siswa') }}">Siswa</a></div>
    <div class="lp-foot-col"><b>Legal</b>@foreach (config('legal.documents') as $d)<a href="{{ route('legal.show', $d['slug']) }}">{{ $d['title'] }}</a>@endforeach</div>
  </div>
  <div class="lp-in lp-copy">© {{ date('Y') }} ParamaEdu.Tech · Solusi Digital untuk Sekolah Modern</div>
</footer>
</body>
</html>
