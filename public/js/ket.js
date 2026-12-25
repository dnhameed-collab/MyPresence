/*
 * Teks keterangan & riwayat (17 Des 2026, semua portal).
 *
 *   class="ket"          teks penjelasan/petunjuk: disembunyikan, dibuka lewat tombol ⓘ (#ketBtn / .ket-dbtn di dialog)
 *   <details class="riw"> bagian riwayat: tertutup, dibuka lewat "Lihat riwayat"
 *
 * Pilihan per HP (Profil → Tampilan), disimpan di localStorage:
 *   mp_ket = '1'  selalu tampilkan keterangan (html.ket-all)
 *   mp_riw = '1'  riwayat langsung terbuka
 * Tombol ⓘ hanya muncul bila halaman/dialog punya keterangan; dibuka sementara (html.ket-on) dan tertutup lagi saat pindah halaman.
 */
(function () {
  if (window.mpKet) return;
  var root = document.documentElement;
  function get(k) { try { return localStorage.getItem(k) === '1'; } catch (e) { return false; } }
  function set(k, on) { try { if (on) localStorage.setItem(k, '1'); else localStorage.removeItem(k); } catch (e) {} apply(); }
  function apply() { root.classList.toggle('ket-all', get('mp_ket')); sync(); }

  var queued = false;
  function sync() {
    queued = false;
    var all = root.classList.contains('ket-all'), on = root.classList.contains('ket-on');
    var b = document.getElementById('ketBtn');
    if (b) {
      var has = !!document.querySelector('main .ket, #page .ket');
      b.hidden = all || !has;
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.title = on ? 'Sembunyikan keterangan' : 'Tampilkan keterangan';
    }
    // Dialog punya tombol ⓘ sendiri (tombol di kepala halaman tertutup latar dialog).
    document.querySelectorAll('dialog .dh').forEach(function (dh) {
      var d = dh.closest('dialog'), has = !all && !!d.querySelector('.ket'), x = dh.querySelector('.ket-dbtn');
      if (has && !x) {
        x = document.createElement('button');
        x.type = 'button'; x.className = 'ket-btn ket-dbtn'; x.setAttribute('data-ket-toggle', ''); x.setAttribute('aria-label', 'Keterangan'); x.textContent = 'i';
        dh.insertBefore(x, dh.querySelector('.x'));
      }
      if (x) { x.hidden = !has; x.setAttribute('aria-pressed', on ? 'true' : 'false'); }
    });
    // Riwayat: tertutup kecuali dipilih "buka otomatis".
    if (get('mp_riw')) document.querySelectorAll('details.riw:not([data-riw])').forEach(function (d) { d.setAttribute('data-riw', ''); d.open = true; });
  }
  function later() { if (!queued) { queued = true; requestAnimationFrame(sync); } }

  document.addEventListener('click', function (e) {
    var t = e.target instanceof Element ? e.target.closest('[data-ket-toggle]') : null;
    if (!t) return;
    e.preventDefault();
    root.classList.toggle('ket-on');
    sync();
  });
  // Pindah halaman: keterangan tertutup lagi.
  window.addEventListener('hashchange', function () { root.classList.remove('ket-on'); later(); });
  document.addEventListener('close', function () { root.classList.remove('ket-on'); later(); }, true);

  function start() {
    apply();
    new MutationObserver(later).observe(document.body, { childList: true, subtree: true });
  }
  root.classList.toggle('ket-all', get('mp_ket'));
  if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);

  window.mpKet = { get: get, set: set, sync: sync };
})();
