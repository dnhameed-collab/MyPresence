<!DOCTYPE html>
<html lang="id" data-portal="admin">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Masuk · {{ $school->name }} — MyPresence</title>
<link rel="icon" href="/pwa/icons/admin-192.png">
<link rel="stylesheet" href="{{ asset('css/portal.css') }}?v=45">
<script src="/js/pw-toggle.js?v=1" defer></script>
<script @nonce>try{var t=localStorage.getItem('mp_theme');document.documentElement.dataset.theme=/^(dark|hadirku|hijau|ceria|pro)$/.test(t)?t:'saas'}catch(e){document.documentElement.dataset.theme='saas'}</script>
<script src="/js/shell.js?v=1" defer></script></head>
<body>
<div class="login"><button type="button" class="th-tg" data-theme-toggle aria-label="Ganti tema terang atau gelap" title="Tema terang/gelap"><x-ti n="moon" class="ti th-l"/><x-ti n="sun" class="ti th-d"/><span class="th-l">Mode gelap</span><span class="th-d">Mode terang</span></button><div class="lwrap">
  <x-login-side app="admin" :school="$school" />
  <form class="lc" method="post" action="{{ route('portal.login') }}">
    @csrf
    <div class="lc-brand"><x-school-brand :school="$school" sub="" :card="true" /></div>
    <x-login-school :school="$school" />
    <h1 class="lc-title">Masuk</h1>
    <p class="lc-sub">Portal Admin Sekolah · gunakan akun yang diberikan sekolah.</p>
    @if (session('ok'))<div class="alert ok">{{ session('ok') }}</div>@endif

    <label for="u">Username / NIK / NIS</label>
    <input id="u" name="username" value="{{ old('username') }}" autocomplete="username" autofocus required placeholder="Admin: username · Guru: NIK · Siswa: NIS">
    <label for="p">Password</label>
    <div class="pw"><input id="p" name="password" type="password" autocomplete="current-password" required><button type="button" class="pw-eye" data-pw-eye="p" aria-controls="p" aria-pressed="false" aria-label="Lihat password" title="Lihat password"><svg class="on" viewBox="0 0 24 24" aria-hidden="true"><path d="M10 12a2 2 0 1 0 4 0a2 2 0 0 0 -4 0"/><path d="M21 12c-2.4 4 -5.4 6 -9 6c-3.6 0 -6.6 -2 -9 -6c2.4 -4 5.4 -6 9 -6c3.6 0 6.6 2 9 6"/></svg><svg class="off" viewBox="0 0 24 24" aria-hidden="true"><path d="M10.585 10.587a2 2 0 0 0 2.829 2.828"/><path d="M16.681 16.673a8.717 8.717 0 0 1 -4.681 1.327c-3.6 0 -6.6 -2 -9 -6c1.272 -2.12 2.712 -3.678 4.32 -4.674m2.86 -1.146a9.055 9.055 0 0 1 1.82 -.18c3.6 0 6.6 2 9 6c-.666 1.11 -1.379 2.067 -2.138 2.87"/><path d="M3 3l18 18"/></svg></button></div>
    <button class="btn w" type="submit">Masuk</button>
    @error('username')<div class="err" role="alert">{{ $message }}</div>@enderror
    @error('password')<div class="err" role="alert">{{ $message }}</div>@enderror

    <div class="lc-links"><a href="{{ route('portal.password.forgot') }}">Lupa password?</a><a href="{{ route('legal.show', 'kebijakan-privasi') }}" target="_blank" rel="noopener">Kebijakan Privasi</a><a href="{{ route('legal.show', 'syarat-layanan') }}" target="_blank" rel="noopener">Syarat Layanan</a></div>
    <p class="hint">Akun baru: pakai password awal yang dibagikan wali kelas/admin, lalu wajib diganti saat pertama masuk.</p>
    <p class="foot">Dikembangkan oleh ParamaEdu.Tech · Solusi Digital untuk Sekolah Modern</p>
  </form>
</div></div>
</body>
</html>
