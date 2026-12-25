/* Halaman siap cetak (QR kelas, QR ekskul): tombol [data-print] memanggil dialog cetak.
 * Berkas terpisah (bukan onclick inline) agar tetap jalan walau server memasang CSP ketat.
 * ?print=1 → dialog cetak langsung muncul setelah QR & font termuat. */
(function () {
  function go() { try { window.focus(); window.print(); } catch (e) { alert('Gunakan menu browser → Cetak (Ctrl+P).'); } }
  function bind() {
    document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function (e) { e.preventDefault(); go(); }); });
    if (/[?&]print=1/.test(location.search)) {
      var ready = document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve();
      ready.then(function () { setTimeout(go, 400); });
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind); else bind();
})();
