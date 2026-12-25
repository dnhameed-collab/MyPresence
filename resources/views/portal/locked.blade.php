<!DOCTYPE html>
<html lang="id" data-portal="admin">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Layanan diblokir sementara · {{ $school->name }} — MyPresence</title>
<link rel="icon" href="/pwa/icons/admin-192.png">
<link rel="stylesheet" href="{{ asset('css/portal.css') }}?v=45">
<script @nonce>try{document.documentElement.dataset.theme=(localStorage.getItem('mp_theme')==='dark'?'dark':'saas')}catch(e){document.documentElement.dataset.theme='saas'}</script>
<script src="/js/shell.js?v=1" defer></script></head>
<body>
<div class="login"><button type="button" class="th-tg" data-theme-toggle aria-label="Ganti tema terang atau gelap" title="Tema terang/gelap"><x-ti n="moon" class="ti th-l"/><x-ti n="sun" class="ti th-d"/><span class="th-l">Mode gelap</span><span class="th-d">Mode terang</span></button><div class="lwrap">
  <x-login-side app="admin" :school="$school" />
  <div class="lc">
    <div class="lc-brand"><x-school-brand :school="$school" sub="" :card="true" /></div>
    <x-login-school :school="$school" />
    <h1 class="lc-title">Layanan diblokir</h1>
    <div class="alert wr" style="margin-top:14px"><b>Layanan diblokir sementara.</b><br>{{ $message }}</div>
    <p class="hint">Data sekolah tetap tersimpan aman. Layanan aktif kembali otomatis setelah pembayaran diterima.</p>
    @auth
      <form method="post" action="{{ route('portal.logout') }}">@csrf<button class="btn w o" type="submit">Keluar</button></form>
    @else
      <a class="btn w" href="{{ route('portal.login') }}" style="text-align:center;display:block">Masuk sebagai admin</a>
    @endauth
    <p class="foot">Dikembangkan oleh ParamaEdu.Tech · Solusi Digital untuk Sekolah Modern</p>
  </div>
</div></div>
</body>
</html>
