/* Panel › Profil saya: unggah foto profil + konfirmasi form. File terpisah karena CSP panel memblokir skrip inline. */
(() => {
  // Konfirmasi sebelum kirim (hapus foto, atur ulang 2FA).
  document.querySelectorAll('form[data-pf-confirm]').forEach((fm) => {
    fm.addEventListener('submit', (e) => { if (!confirm(fm.dataset.pfConfirm)) e.preventDefault(); });
  });

  const f = document.getElementById('pf-photo-file'), btn = document.getElementById('pf-photo-btn');
  if (!f) return;
  btn?.addEventListener('click', () => f.click());

  // Foto diperkecil dulu di browser (sisi terpanjang 1280 px, JPEG) supaya foto HP besar tetap lolos batas unggah hosting.
  // Server tetap memeriksa isi berkas dan memotong persegi 512 px. Bila pengecilan gagal, berkas asli yang dikirim.
  const shrink = (file) => new Promise((done) => {
    const url = URL.createObjectURL(file), img = new Image();
    const fail = () => { URL.revokeObjectURL(url); done(file); };
    img.onload = () => {
      try {
        const k = Math.min(1, 1280 / Math.max(img.naturalWidth, img.naturalHeight));
        const c = document.createElement('canvas');
        c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
        const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
        c.toBlob((b) => { URL.revokeObjectURL(url); done(b ? new File([b], 'foto.jpg', { type: 'image/jpeg' }) : file); }, 'image/jpeg', 0.9);
      } catch (_) { fail(); }
    };
    img.onerror = fail;
    img.src = url;
  });

  let busy = false;
  f.addEventListener('change', async () => {
    const x = f.files[0]; if (!x || busy) return;
    const okName = /\.(jpe?g|jpe|jfif|png)$/i.test(x.name), okType = /^image\/(jpe?g|pjpeg|png)$/i.test(x.type || '');
    if (!okName && !okType) { alert('Foto harus berformat JPG/JPEG atau PNG.'); f.value = ''; return; }
    busy = true;
    if (btn) { btn.disabled = true; btn.textContent = 'Mengunggah…'; }
    let out = x;
    try { out = await shrink(x); } catch (_) { out = x; }
    if (out.size > 10 * 1024 * 1024) {
      alert('Ukuran foto maksimal 10 MB.'); f.value = ''; busy = false;
      if (btn) { btn.disabled = false; btn.textContent = 'Unggah foto'; }
      return;
    }
    if (out !== x) { try { const dt = new DataTransfer(); dt.items.add(out); f.files = dt.files; } catch (_) { /* browser lama: kirim berkas asli */ } }
    f.form.submit();
  });
})();
