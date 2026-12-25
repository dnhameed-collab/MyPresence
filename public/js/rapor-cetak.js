/*
 * Menyusun rapor (/rapor/{kelas}) menjadi lembar A4: lembar pertama dimulai dari judul + identitas,
 * header ringkas + "Halaman x dari n" di lembar berikutnya, judul tabel diulang.
 * Sumbernya .page yang sudah dirender server. Bila skrip gagal, .page dibiarkan dan tetap bisa dicetak.
 */
(function () {
  'use strict';
  var akar = document.getElementById('rapor');
  if (!akar) return;
  var tombol = document.querySelector('[data-action="print"]');
  if (tombol) tombol.disabled = true; // jangan mencetak saat lembar masih disusun

  // Ukuran huruf (px) dicoba dari yang terbesar sampai rapor satu siswa muat MAKS lembar.
  var MAKS = 2, HURUF = [12, 11.5, 11, 10.5, 10, 9.5, 9];
  function susunPas(page) {
    for (var i = 0; i < HURUF.length; i++) {
      var hasil = susun(page, HURUF[i]);
      if (hasil.length <= MAKS && !hasil.some(function (x) { return x.classList.contains('meluber'); }) || i === HURUF.length - 1) return;
      hasil.forEach(function (x) { x.remove(); });
    }
  }

  function susun(page, huruf) {
    var ringkas = page.querySelector('template').content.firstElementChild;
    var semua = [], lembar, isi;

    function lembarBaru() {
      lembar = document.createElement('section');
      lembar.className = 'lembar';
      lembar.style.setProperty('--f', huruf + 'px');
      isi = document.createElement('div');
      isi.className = 'isi';
      var kaki = document.createElement('footer');
      kaki.className = 'kaki';
      if (!semua.length) kaki.setAttribute('data-halaman', '');
      if (semua.length) lembar.append(ringkas.cloneNode(true));
      lembar.append(isi, kaki);
      akar.insertBefore(lembar, page);
      semua.push(lembar);
    }
    function penuh() { return isi.scrollHeight > isi.clientHeight + 1; }
    // Satu blok yang lebih tinggi dari satu lembar tidak dipotong; lembarnya memanjang.
    function luber() { if (penuh()) lembar.classList.add('meluber'); }

    function taruhTabel(sumber) {
      var tabel, badan, judul = null;
      function tabelBaru() {
        tabel = sumber.cloneNode(false);
        tabel.append(sumber.tHead.cloneNode(true));
        badan = document.createElement('tbody');
        tabel.append(badan);
        isi.append(tabel);
      }
      tabelBaru();
      Array.prototype.forEach.call(sumber.tBodies[0].rows, function (asli) {
        var baris = asli.cloneNode(true);
        if (asli.classList.contains('judul')) { judul = baris; badan.append(baris); return; }
        badan.append(baris);
        if (!penuh()) return;
        var pertama = judul && baris.previousElementSibling === judul; // judul kelompok jangan tertinggal sendirian
        var sebelum = badan.rows.length - (pertama ? 2 : 1);
        if (sebelum > 0 || isi.children.length > 1) {
          baris.remove();
          if (pertama) judul.remove();
          if (!badan.rows.length) tabel.remove();
          lembarBaru();
          tabelBaru();
          if (judul) {
            if (!pertama) {
              judul = judul.cloneNode(true);
              if (!/ \(lanjutan\)$/.test(judul.cells[0].textContent)) judul.cells[0].append(' (lanjutan)');
            }
            badan.append(judul);
          }
          badan.append(baris);
        }
        luber();
      });
    }

    lembarBaru();
    Array.prototype.forEach.call(page.children, function (asli) {
      if (asli.tagName === 'TEMPLATE') return;
      if (asli.hasAttribute('data-pecah')) { taruhTabel(asli); return; }
      var blok = asli.cloneNode(true);
      isi.append(blok);
      if (!penuh()) return;
      if (isi.children.length > 1) { blok.remove(); lembarBaru(); isi.append(blok); }
      luber();
    });

    semua.forEach(function (x, i) {
      x.querySelectorAll('[data-halaman]').forEach(function (h) { h.textContent = 'Halaman ' + (i + 1) + ' dari ' + semua.length; });
    });
    return semua;
  }

  // Layar HP: lembar diperkecil supaya muat selebar layar. Cetakan tidak terpengaruh.
  function skala() {
    akar.style.setProperty('--skala', Math.min(1, document.documentElement.clientWidth / 810).toFixed(4));
  }

  function siapkanAset() {
    var tunggu = [400, 600, 700].map(function (w) { return document.fonts.load(w + ' 12px Poppins'); });
    return Promise.race([Promise.allSettled(tunggu), new Promise(function (ok) { setTimeout(ok, 4000); })]);
  }

  siapkanAset().then(function () {
    var pages = Array.prototype.slice.call(akar.querySelectorAll('.page'));
    try {
      pages.forEach(susunPas);
      var lembar = akar.querySelectorAll('.lembar');
      if (lembar.length) lembar[lembar.length - 1].classList.add('akhir');
      var gaya = document.createElement('style');
      gaya.textContent = '@page{size:A4 portrait;margin:0}';
      document.head.append(gaya);
      pages.forEach(function (p) { p.remove(); });
      akar.classList.add('siap');
      skala();
      window.addEventListener('resize', skala);
    } catch (e) {
      akar.querySelectorAll('.lembar').forEach(function (x) { x.remove(); });
      console.error('Rapor gagal disusun per lembar, memakai tampilan biasa.', e);
    }
  }).finally(function () { if (tombol) tombol.disabled = false; });
})();
