/*
 * Tombol mata di kolom password halaman login (portal admin & panel), tanpa skrip inline (CSP).
 *   <div class="pw"><input id="p" type="password"><button type="button" class="pw-eye" data-pw-eye="p" aria-pressed="false">…</button></div>
 * Isi password kembali tersembunyi saat formulir dikirim, supaya pengelola password browser tetap mengenalinya.
 */
(function () {
  if (window.__mpPwToggle) return;
  window.__mpPwToggle = true;
  function set(b, show) {
    var i = document.getElementById(b.getAttribute('data-pw-eye'));
    if (!i) return;
    i.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', String(show));
    var t = show ? 'Sembunyikan password' : 'Lihat password';
    b.setAttribute('aria-label', t); b.title = t;
  }
  document.addEventListener('mousedown', function (e) {
    if (e.target instanceof Element && e.target.closest('[data-pw-eye]')) e.preventDefault();
  });
  document.addEventListener('click', function (e) {
    var b = e.target instanceof Element ? e.target.closest('[data-pw-eye]') : null;
    if (b) set(b, b.getAttribute('aria-pressed') !== 'true');
  });
  document.addEventListener('submit', function (e) {
    if (e.target instanceof HTMLFormElement) e.target.querySelectorAll('[data-pw-eye]').forEach(function (b) { set(b, false); });
  }, true);
})();
