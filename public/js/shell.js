/**
 * Kerangka halaman Blade (portal admin & panel): menu akun, ganti tema, sidebar ciut.
 * Aplikasi PWA (/admin, /guru, /siswa) punya logika sendiri di /pwa/app.js.
 */
(function () {
  'use strict';
  var wide = function () { return window.matchMedia('(min-width:1025px)').matches; };
  var nav = document.getElementById('nav');

  // Desktop: sidebar yang diciutkan diingat antar halaman.
  try { if (nav && wide() && localStorage.getItem('mp_side') === 'min') nav.checked = true; } catch (e) {}
  if (nav) nav.addEventListener('change', function () {
    if (wide()) try { localStorage.setItem('mp_side', nav.checked ? 'min' : ''); } catch (e) {}
  });

  document.addEventListener('click', function (e) {
    var t = e.target instanceof Element ? e.target : null;
    // Tutup menu akun saat klik di luar.
    document.querySelectorAll('details.um[open]').forEach(function (d) { if (!t || !d.contains(t)) d.open = false; });
    // Tema terang/gelap (disimpan sama dengan aplikasi PWA).
    if (t && t.closest('[data-theme-toggle]')) {
      var dark = document.documentElement.dataset.theme !== 'dark';
      document.documentElement.dataset.theme = dark ? 'dark' : 'saas';
      try { localStorage.setItem('mp_theme', dark ? 'dark' : 'saas'); } catch (e2) {}
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    document.querySelectorAll('details.um[open]').forEach(function (d) { d.open = false; });
    if (nav && !wide()) nav.checked = false;
  });
})();
