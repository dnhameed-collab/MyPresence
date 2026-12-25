<!DOCTYPE html>
<html lang="id" data-portal="admin">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Verifikasi 2 langkah · {{ $school->name }} — MyPresence</title>
<link rel="icon" href="/pwa/icons/admin-192.png">
<link rel="stylesheet" href="{{ asset('css/portal.css') }}?v=45">
<script @nonce>try{document.documentElement.dataset.theme=(localStorage.getItem('mp_theme')==='dark'?'dark':'saas')}catch(e){document.documentElement.dataset.theme='saas'}</script>
<script src="/js/shell.js?v=1" defer></script></head>
<body>
<div class="login"><button type="button" class="th-tg" data-theme-toggle aria-label="Ganti tema terang atau gelap" title="Tema terang/gelap"><x-ti n="moon" class="ti th-l"/><x-ti n="sun" class="ti th-d"/><span class="th-l">Mode gelap</span><span class="th-d">Mode terang</span></button><div class="lwrap">
  <x-login-side app="admin" :school="$school" />
  <form class="lc" method="post" action="{{ route('portal.2fa') }}">
    @csrf
    <div class="lc-brand"><x-school-brand :school="$school" sub="" :card="true" /></div>
    <x-login-school :school="$school" />
    <h1 class="lc-title">Verifikasi 2 langkah</h1>
    <p class="lc-sub">Masukkan kode 6 digit dari aplikasi authenticator, atau salah satu kode cadangan.</p>
    <label for="code">Kode verifikasi</label>
    <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus required style="font-size:22px;letter-spacing:6px;text-align:center">
    <button class="btn w" type="submit">Verifikasi</button>
    @error('code')<div class="err" role="alert">{{ $message }}</div>@enderror
    <p class="hint"><a href="{{ route('portal.login') }}">Kembali ke halaman masuk</a></p>
    <p class="foot">Dikembangkan oleh ParamaEdu.Tech · Solusi Digital untuk Sekolah Modern</p>
  </form>
</div></div>
</body>
</html>
