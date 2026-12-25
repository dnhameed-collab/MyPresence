/* MyPresence PWA — menu prototipe yang dilengkapi:
 * Admin/guru : Absensi guru (hadir sekolah → masuk kelas), CBT, Leger Rapor, Ekstrakurikuler, MP-Library, piket & jurnal kelas di Wali Kelas.
 * Siswa      : Ekstrakurikuler, Struktur Kelas, Jadwal Piket, MP-Library, Jurnal Kelas pengurus, Tugas-Ku per folder mapel.
 */
const { api, S, $, $$, esc, avatar, withAvatar, fd, dueText, pastDue, hdr, riw, empty, toast, dialog, go, render, todayStr } = window.MP;
const { startCamera, stopCamera } = window.MP.camera;

const isAdmin = () => S.user.role === 'admin';
const isStudent = () => S.user.role === 'student';
const table = (head, rows, emptyText = 'Belum ada data.') => `<div class="sc"><table><tr>${head.map((h) => `<th>${h}</th>`).join('')}</tr>${rows.length
  ? rows.map((r) => `<tr>${r.map((c) => `<td class="${String(c).length > 60 ? 'wrap' : ''}">${c ?? ''}</td>`).join('')}</tr>`).join('')
  : `<tr><td colspan="${head.length}" class="mu">${emptyText}</td></tr>`}</table></div>`;
const pl = (label, tone) => `<span class="pl ${tone}">${esc(label)}</span>`;
const fsz = (n) => !n ? '-' : n < 1048576 ? Math.max(1, Math.round(n / 1024)) + ' KB' : (n / 1048576).toFixed(1).replace('.', ',') + ' MB';
const dt = (iso) => iso ? new Date(iso).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '-';
const tabs = (items, cur) => `<div class="tabs" role="tablist">${items.map(([v, l]) => `<button type="button" role="tab" data-tab="${v}" aria-selected="${cur === v}" class="${cur === v ? 'on' : ''}">${l}</button>`).join('')}</div>`;
/** Tab mengubah satu parameter hash (mis. ?k=pramuka) agar bisa dibagikan & tombol kembali bekerja. */
const bindTabs = (el, key, extra = {}) => $$('[data-tab]', el).forEach((b) => (b.onclick = () => go(S.route, { ...S.query, ...extra, [key]: b.dataset.tab })));
const busy = async (btn, fn) => { if (btn) btn.disabled = true; try { await fn(); } catch (x) { toast(x.message, true); } finally { if (btn) btn.disabled = false; } };
/** Buka tab baru langsung saat diklik (agar tidak diblokir), lalu arahkan setelah alamatnya didapat. */
/**
 * Foto tugas dikecilkan di HP sebelum diunggah (hemat kuota, cepat di sinyal lemah): sisi terpanjang ≤ 1600 px, JPG ±0,75,
 * target ≤ 500 KB. Didekode langsung dalam ukuran kecil bila browser mendukung agar RAM HP tidak melonjak pada foto 48 MP.
 * Bila gagal (browser lama/format aneh), berkas asli tetap dikirim dan dikecilkan server.
 */
async function shrinkPhoto(file, maxSide = 1600, target = 500 * 1024) {
  if (file.size <= 350 * 1024 || typeof createImageBitmap !== 'function') return file;
  let im = null; const c = document.createElement('canvas');
  try {
    try { im = await createImageBitmap(file, { imageOrientation: 'from-image', resizeWidth: maxSide, resizeQuality: 'high' }); } catch { im = await createImageBitmap(file); }
    const k = Math.min(1, maxSide / Math.max(im.width, im.height));
    c.width = Math.round(im.width * k); c.height = Math.round(im.height * k);
    const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(im, 0, 0, c.width, c.height);
    let best = null;
    for (const q of [0.78, 0.68, 0.58]) { const b = await new Promise((r) => c.toBlob(r, 'image/jpeg', q)); if (b) best = b; if (b && b.size <= target) break; }
    if (!best || best.size >= file.size) return file;
    return new File([best], (file.name || 'tugas').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
  } catch { return file; }
  finally { im?.close?.(); c.width = c.height = 0; }
}

async function openInNewTab(getUrl) {
  const w = window.open('about:blank', '_blank');
  try { const url = await getUrl(); if (w) w.location = url; else location.href = url; } catch (x) { w?.close(); toast(x.message, true); }
}

// ══════════════════════════ ABSENSI GURU ══════════════════════════
const STATUS_TONE = { hadir: 'ok', telat: 'wr', belum: 'wr', tidak: 'er', jadwal: 'mu' };

async function teacherSelf(box) {
  const m = await api('teacher-attendance/me');
  const ok = (b) => `<span class="d ${b ? 'ok' : 'er'}">${b ? '✓' : '!'}</span>`;
  const online = navigator.onLine && !S.offline;
  const done = m.blocks.filter((b) => b.entry).length;
  box.innerHTML = `
    <div class="card"><div class="steps2">
      <span class="pl ${m.blocks.length && done === m.blocks.length ? 'ok' : 'wr'}">Masuk kelas ${done}/${m.blocks.length}</span></div>
      <p class="ket mu" style="margin-top:8px">Absen guru = scan <b>QR kelas</b> setiap masuk kelas sesuai jadwal mengajar (QR yang sama dengan presensi siswa). Bisa scan mulai 15 menit sebelum jam ke- dimulai. Terlambat bila lewat ${m.late_minutes} menit dari jam mulai; lewat jam selesai = tidak masuk.</p>
      <div class="checks" style="margin-top:10px">
        <div class="check-row">${ok(online)}<span>${online ? 'Tersambung ke internet' : 'Tidak ada internet — absensi wajib online'}</span></div>
        <div class="check-row">${ok(m.on_school_network)}<span>${m.on_school_network ? 'Tersambung ke WiFi sekolah' : 'Sambungkan HP ke WiFi sekolah dulu'}</span></div>
        <div class="check-row">${ok(m.on_registered_device)}<span>${m.on_registered_device ? 'HP ini terdaftar untuk akunmu' : 'HP ini belum terdaftar. Keluar lalu masuk lagi dari HP-mu.'}</span></div>
      </div></div>
    <div class="card"><b>Masuk kelas hari ini (sesuai jadwal)</b><div style="margin-top:10px">
      ${m.blocks.length ? m.blocks.map((b) => `<div class="lesson blk"><div class="tm">${esc(b.from || '')}–${esc(b.to || '')}<small>Jam ke-${b.period_start}${b.period_end > b.period_start ? '–' + b.period_end : ''}</small></div>
        <div><div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:6px"><b>${esc(b.classroom?.name)}</b>${pl(b.status_label, b.status_tone)}</div>
          <div class="mu">${esc(b.subject)}${b.entry ? ' · masuk ' + esc(b.entry.time) + (b.entry.method === 'manual' ? ' (manual)' : '') : ''}</div>
          ${b.entry ? '' : (b.status === 'jadwal' || b.status === 'belum') ? `<button class="btn sm" type="button" data-enter="${b.schedule_id}" data-kelas="${esc(b.classroom?.name)}">${ti('qrcode')} Scan QR kelas</button>` : ''}</div></div>`).join('')
        : empty(m.is_school_day ? 'Tidak ada jadwal mengajar hari ini.' : (m.holiday ? 'Hari ini libur: ' + m.holiday + '. Tidak ada kewajiban masuk kelas.' : 'Hari ini bukan hari sekolah.'))}</div></div>
    ${riw('Riwayat kehadiran saya', m.history.length ? m.history.length + ' catatan' : '', table(['Tanggal', 'Jenis', 'Waktu', 'Status'],
      m.history.map((h) => [fd(h.date), esc(h.kind), esc(h.time) + (h.method === 'manual' ? ' <span class="mu">manual</span>' : ''), pl(h.status === 'telat' ? 'Terlambat' : 'Hadir', h.status === 'telat' ? 'wr' : 'ok')]), 'Belum ada riwayat.'))}`;

  $$('[data-enter]', box).forEach((b) => (b.onclick = () => {
    const id = +b.dataset.enter;
    const d = dialog('Scan QR kelas ' + b.dataset.kelas, `<div id="ecam"></div>
      <form class="row" id="eform" style="margin-top:10px"><div><label for="ecode">atau ketik kode QR kelas</label><input id="ecode" autocapitalize="characters" autocomplete="off" placeholder="MP-…" maxlength="40" required></div><button class="btn nf">Kirim</button></form>`, async (dlg) => {
      const send = async (code) => {
        stopCamera();
        try { const r = await api('teacher-attendance/enter', { method: 'POST', body: { schedule_id: id, code: code.trim() } }); dlg.close(); toast(r.message); navigator.vibrate?.(120); render(); }
        catch (x) { toast(x.message, true); }
      };
      $('#eform', dlg).onsubmit = (e) => { e.preventDefault(); send($('#ecode', dlg).value); };
      try { await startCamera($('#ecam', dlg), send, { hint: 'Arahkan kamera ke QR kelas ' + b.dataset.kelas + '.' }); } catch (x) { $('#ecam', dlg).innerHTML = `<p class="mu">${esc(x.message)}</p>`; }
    });
    d.addEventListener('close', stopCamera);
  }));
}

async function teacherMonitor(box, q) {
  const date = q.tgl || todayStr(), view = q.v || 'rekap';
  const r = await api('teacher-attendance?date=' + date);
  const s = r.summary;
  box.innerHTML = `
    <div class="gr">
      <div class="card"><div class="mu">Guru sudah masuk kelas</div><div class="big">${s.present ?? 0}/${s.scheduled ?? s.teachers}</div><div class="bar"><i style="width:${s.scheduled ? (s.present / s.scheduled) * 100 : 0}%"></i></div><div class="mu">guru yang mengajar hari ini</div></div>
      <div class="card"><div class="mu">Masuk kelas</div><div class="big">${s.entered}/${s.blocks}</div><div class="mu">${s.blocks} blok jadwal</div></div>
      <div class="card"><div class="mu">Terlambat</div><div class="big">${s.telat}</div></div>
      <div class="card"><div class="mu">Belum masuk</div><div class="big">${s.belum}</div></div>
      <div class="card"><div class="mu">Tidak masuk</div><div class="big" style="color:${s.tidak ? 'var(--er)' : 'inherit'}">${s.tidak}</div></div>
    </div>
    <div class="card">
      <div class="tabs" role="tablist" style="margin-bottom:14px">${[['rekap', 'Rekap per guru', 'users'], ['kelas', 'Masuk per jadwal', 'calendar-week']].map(([v, l, i]) => `<button type="button" role="tab" data-tab="${v}" aria-selected="${view === v}" class="${view === v ? 'on' : ''}">${ti(i)} ${l}</button>`).join('')}</div>
      <div class="row" style="align-items:end;gap:10px">
        <div style="flex:none;width:200px;min-width:0"><label for="gdt">Tanggal</label><input id="gdt" type="date" value="${esc(date)}" max="${todayStr()}"></div>
        <button class="btn o nf" id="gtoday" type="button" style="flex:none;min-width:0">${ti('calendar')} Hari ini</button></div>
      <p class="ket mu" style="margin-top:8px">Guru absen setiap masuk kelas sesuai jadwal mengajar dengan scan QR kelas (jam ke- mengikuti Jam KBM). Terlambat bila lewat 10 menit dari jam mulai. Guru yang tidak scan sampai jam pelajaran selesai dihitung tidak masuk.</p></div>
    <div class="card">${view === 'rekap'
      ? `<b>Rekap kehadiran guru · ${fd(date)}</b><div style="margin-top:10px">${table(['Guru', 'Mapel', 'Jadwal', 'Masuk', 'Terlambat', 'Belum', 'Tidak', 'Status'], r.teachers.map((t) => [
          withAvatar(t.teacher.name, t.teacher.photo_url, esc(t.teacher.name)), esc(t.teacher.subject || '-'),
          t.blocks ? `${t.blocks} blok · ${t.hours} jam` : '-', t.hadir + t.telat, t.telat, t.belum, t.tidak, pl(t.state[0], t.state[1])]), 'Belum ada guru.')}</div>`
      : `<b>Masuk kelas sesuai jadwal · ${fd(date)}</b><div style="margin-top:10px">${table(['Jam ke-', 'Waktu', 'Kelas', 'Mapel', 'Guru', 'Masuk', 'Status', ''], r.blocks.map((b) => [
          b.period_start + (b.period_end > b.period_start ? '–' + b.period_end : ''), esc((b.from || '') + '–' + (b.to || '')), esc(b.classroom?.name), esc(b.subject), esc(b.teacher?.name),
          b.entry ? esc(b.entry.time) + (b.entry.method === 'manual' ? ' <span class="mu">manual</span>' : '') : '-', pl(b.status_label, b.status_tone),
          b.entry || b.status === 'jadwal' ? '' : `<button class="btn o sm" type="button" data-ment="${b.schedule_id}">Catat masuk</button>`]),
          r.is_school_day ? 'Tidak ada jadwal mengajar pada tanggal ini.' : (r.holiday ? 'Libur: ' + r.holiday + '.' : 'Bukan hari sekolah.'))}</div>`}</div>`;

  $('#gdt', box).onchange = (e) => go('qr', { t: 'guru', v: view, tgl: e.target.value || todayStr() });
  $('#gtoday', box).onclick = () => go('qr', { t: 'guru', v: view });
  bindTabs(box, 'v');
  $$('[data-ment]', box).forEach((b) => (b.onclick = () => busy(b, async () => {
    const x = await api('teacher-attendance/manual-enter', { method: 'POST', body: { schedule_id: +b.dataset.ment, date } }); toast(x.message); render();
  })));
}

// ══════════════════════════ EKSTRAKURIKULER (Pramuka, PMR, Basket, Badminton, Volleyball) ══════════════════════════
// Rute & kunci fitur tetap "pembiasaan" (paket, data, tautan lama); daftar ekskul datang dari server (App\Support\Ekskul).
const EKSKUL_DESC = {
  pramuka: 'Latihan rutin, perkemahan, dan kegiatan kepramukaan.',
  pmr: 'Palang Merah Remaja: latihan pertolongan pertama dan kegiatan kemanusiaan.',
  basket: 'Latihan rutin dan pertandingan tim basket sekolah.',
  badminton: 'Latihan rutin dan pertandingan bulu tangkis.',
  volleyball: 'Latihan rutin dan pertandingan tim bola voli sekolah.',
};
async function pembiasaan(el, q) {
  const admin = isAdmin();
  // Daftar ekskul dulu (tab), baru isi ekskul yang dipilih.
  const C = await api('habit-coordinators').catch(() => ({ mine: [], kinds: [] }));
  const KINDS = (C.kinds || []).length ? C.kinds : [{ key: 'pramuka', label: 'Pramuka', icon: 'campfire' }];
  const cur = KINDS.find((k) => k.key === q.k) || KINDS[0];
  const kind = cur.key, title = cur.label, icon = cur.icon || 'award';
  const [items, T, INFO, P] = await Promise.all([
    api('habits?kind=' + kind),
    admin ? api('teachers').catch(() => []) : [],
    api('announcements?category=' + kind).catch(() => []),
    import('./pages.js' + new URL(import.meta.url).search), // announcementItem & bilah format B/I/S (sama dengan menu Informasi)
  ]);
  const coord = C[kind];
  const mine = (C.mine || []).includes(kind); // hanya guru pembina yang mengisi data
  const desc = EKSKUL_DESC[kind] || 'Kegiatan ekstrakurikuler sekolah.';
  // Tampilan disamakan dengan menu "Agenda": tab berikon, kartu pembina, formulir, daftar entri.
  el.innerHTML = hdr('Ekstrakurikuler', mine ? `Anda pembina ${esc(title)}: informasi & dokumentasi yang Anda unggah dilihat admin, guru, dan siswa` : KINDS.map((k) => esc(k.label)).join(' · ') + ' · diisi oleh guru pembina masing-masing')
    + `<div class="tabs wrap" role="tablist">${KINDS.map((k) => `<button type="button" role="tab" data-tab="${k.key}" aria-selected="${k.key === kind}" class="${k.key === kind ? 'on' : ''}">${ti(k.icon || 'award')} ${esc(k.label)}${(C.mine || []).includes(k.key) ? ' <span class="chip nf" style="font-size:10px">Anda</span>' : ''}</button>`).join('')}</div>`
    + (admin ? `<form class="card coord" id="cf">${coord?.photo_url ? avatar(coord.name, coord.photo_url, 'coord-ic coord-ph') : `<span class="coord-ic">${ti('user')}</span>`}<div class="coord-body"><span class="mu">Pembina ${esc(title)} · yang mengisi data ekskul ini</span>
        <b>${coord ? esc(coord.name) : '<span class="mu">Belum dipilih</span>'}</b></div>
        <select name="teacher_id" aria-label="Pilih pembina ${esc(title)}"><option value="">— Pilih guru —</option>${T.map((t) => `<option value="${t.id}" ${coord?.id === t.id ? 'selected' : ''}>${esc(t.name)}</option>`).join('')}</select>
        <button class="btn o">Simpan pembina</button></form>`
      : `<div class="card coord">${coord?.photo_url ? avatar(coord.name, coord.photo_url, 'coord-ic coord-ph') : `<span class="coord-ic">${ti('user')}</span>`}<div class="coord-body"><span class="mu">Pembina ${esc(title)}</span><b>${coord ? esc(coord.name) : '<span class="mu">Belum ditentukan admin</span>'}</b></div></div>`)
    + (admin && !mine ? `<div class="ket alert in">Admin menentukan pembina tiap ekskul. Informasi & dokumentasi ${esc(title)} diisi oleh guru pembinanya; admin, guru, dan siswa melihat.</div>` : '')
    // ── Kolom informasi ekskul (sama dengan menu Informasi): pembina menulis, semua peran membaca ──
    + (mine ? `<form class="card" id="pif"><b>${ti('speakerphone')} Kirim informasi ${esc(title)}</b><p class="ket mu" style="margin:2px 0 0">Pengumuman kegiatan ${esc(title)}: jadwal latihan, lomba, perlengkapan. Tampil di dashboard dan menu Ekstrakurikuler.</p>
        <input type="hidden" name="category" value="${kind}">
        <div class="row"><div style="flex:3"><label for="piT">Judul</label><input id="piT" name="title" required maxlength="120" placeholder="Mis. Jadwal latihan ${esc(title)} pekan ini"></div>
        <div><label for="piA">Tujuan</label><select id="piA" name="audience"><option value="semua">Guru dan siswa</option><option value="guru">Guru saja</option><option value="siswa">Siswa saja</option></select></div></div>
        <div class="fmt-head"><label for="pib">Isi informasi</label><span class="fmt-bar" role="toolbar" aria-label="Format teks">
          <button type="button" data-fmt="*" title="Tebal (*teks*)" aria-label="Tebal"><b>B</b></button><button type="button" data-fmt="_" title="Miring (_teks_)" aria-label="Miring"><i>I</i></button><button type="button" data-fmt="~" title="Coret (~teks~)" aria-label="Coret"><s>S</s></button></span></div>
        <textarea id="pib" name="body" rows="4" required maxlength="3000" placeholder="Blok teks lalu tekan B / I, atau ketik *tebal* dan _miring_ seperti di WhatsApp."></textarea>
        <div class="fmt-prev" id="pibp" hidden><span class="mu">Pratinjau:</span><div class="prose"></div></div>
        <button class="btn" style="margin-top:12px">Kirim informasi</button></form>` : '')
    + `<div class="card"><b>Informasi ${esc(title)}</b><div class="list" style="margin-top:10px">${INFO.length
      ? INFO.map((a) => `<div class="info-row">${P.announcementItem(a, true)}<span class="ann-act">${P.announcementActions(a)}</span></div>`).join('')
      : empty('Belum ada informasi ' + esc(title) + '.', coord ? 'Informasi ditulis oleh ' + esc(coord.name) + '.' : 'Admin belum menentukan pembina ekskul ini.')}</div></div>`
    + (mine ? `<form class="card" id="hf"><b>${ti(icon)} Kirim dokumentasi ${esc(title)}</b><p class="ket mu" style="margin:2px 0 0">${desc}</p>
      <div class="row">
        <div style="flex:3;min-width:200px"><label for="ht">Judul / nama kegiatan</label><input id="ht" name="title" maxlength="120" placeholder="Mis. Latihan ${esc(title)} pekan ini"></div>
        <div style="flex:2;min-width:200px"><label for="hfile">Berkas JPG, PNG, atau PDF</label><input id="hfile" name="file" type="file" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" required></div></div>
      <p class="ket mu" style="margin:6px 0 0;font-size:12px">Foto dikecilkan otomatis; PDF maksimal 2 MB.</p>
      <button class="btn" style="margin-top:12px">Kirim dokumentasi</button></form>` : '')
    + `<div class="card"><div class="row" style="align-items:center"><b style="flex:1">Dokumentasi ${esc(title)}</b><span class="chip nf" style="flex:none;min-width:0;width:auto">${items.length} berkas</span></div><div class="list" style="margin-top:10px">${items.length
      ? items.map((x) => `<div class="info-row"><div class="item"><div class="grow"><div class="t"><span class="chip ann-cat ann-${kind}">${esc(title)}</span> ${esc(x.title)}</div>
          <a class="ann-file" href="${esc(x.url)}" target="_blank" rel="noopener">${ti(x.file_type === 'PDF' ? 'file-type-pdf' : 'eye')} ${x.file_type === 'PDF' ? 'Buka PDF' : 'Lihat foto'}</a>
          <div class="mu" style="font-size:11px;margin-top:4px">${dt(x.created_at)}${x.by ? ' · ' + esc(x.by) : ''}${x.by_student ? ' (kiriman siswa lama)' : ''}</div></div></div>
          ${x.can_delete ? `<button class="linkbtn" data-del="${x.id}" type="button">Hapus</button>` : ''}</div>`).join('')
      : empty('Belum ada dokumentasi ' + esc(title) + '.', coord ? 'Dokumentasi diisi oleh ' + esc(coord.name) + '.' : 'Admin belum menentukan pembina ekskul ini.')}</div></div>`;
  bindTabs(el, 'k');
  const cf = $('#cf', el);
  if (cf) cf.onsubmit = (e) => { e.preventDefault(); busy($('button', cf), async () => { const r = await api('info-coordinators/' + kind, { method: 'PUT', body: { teacher_id: cf.teacher_id.value ? +cf.teacher_id.value : null } }); toast(r.message); render(); }); };
  const hf = $('#hf', el);
  if (hf) hf.onsubmit = (e) => {
    e.preventDefault();
    const fd2 = new FormData(e.target); fd2.append('kind', kind);
    busy($('button', e.target), async () => { const r = await api('habits', { method: 'POST', form: fd2 }); toast(r.message); render(); });
  };
  const pif = $('#pif', el);
  if (pif) {
    P.bindFormat($('#pib', el), $('#pibp', el), el);
    pif.onsubmit = (e) => { e.preventDefault(); busy($('button.btn', pif), async () => { const r = await api('announcements', { method: 'POST', form: new FormData(pif) }); toast(r.message); render(); }); };
  }
  P.bindAnnouncementActions(el, INFO, render);
  $$('[data-del]', el).forEach((b) => (b.onclick = () => { if (confirm('Hapus berkas ini?')) busy(b, async () => { await api('habits/' + b.dataset.del, { method: 'DELETE' }); toast('Berkas dihapus.'); render(); }); }));
}

// ══════════════════════════ MP-LIBRARY ══════════════════════════
// Penampil terlindung (watermark, blokir unduh/salin/cetak, log audit) ada di library-viewer.js.
const LV = () => import('./library-viewer.js' + new URL(import.meta.url).search);
const accessPill = (x) => x.type === 'link' ? pl('Tautan luar', 'mu') : x.allow_download ? pl(`Unduh ≤${x.download_limit}x/hari`, 'wr') : pl('Hanya baca', 'ok');
/** Tautan luar → tab baru (harus dibuka langsung saat klik agar tidak diblokir); berkas → penampil terlindung. */
function openLib(btn, x, onOpened) {
  if (x.type === 'link') return openInNewTab(async () => { const r = await api('library/' + x.id + '/open', { method: 'POST' }); onOpened?.(r); return r.url; });
  busy(btn, async () => (await LV()).openProtected(x.id, x.type, { onOpened }));
}
const fdt = (iso) => new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });

async function libraryStaff(el) {
  const [L, classes] = await Promise.all([api('library'), api('classrooms').catch(() => [])]);
  const mp = S.user.teacher?.subject || '';
  el.innerHTML = hdr('MP-Library', 'Perpustakaan digital sekolah. Koleksi dibaca di penampil terlindung ber-watermark; setiap akses tercatat', '', true) + `
    <div class="gr"><div class="card"><div class="mu">Total koleksi</div><div class="big">${L.stats.total}</div></div>
      <div class="card"><div class="mu">Total dibuka siswa</div><div class="big">${L.stats.reads}</div></div>
      <div class="card"><div class="mu">Siswa yang aktif membaca</div><div class="big">${L.stats.active_readers}</div></div></div>
    <form class="card" id="lf"><b>Tambah bahan bacaan</b><p class="ket mu" style="margin:4px 0 10px">Unggah PDF, JPG, atau PNG (PDF maks. 20 MB), atau isi tautan untuk berkas besar seperti Google Drive (tautan luar tidak bisa dilindungi).${isAdmin() ? '' : ' Kamu hanya bisa menghapus koleksi yang kamu tambahkan sendiri.'}</p>
      <div class="row"><div style="flex:3;min-width:200px"><label for="lbJ">Judul</label><input id="lbJ" name="title" maxlength="120" required placeholder="Contoh: Modul Farmakologi Dasar"></div>
        <div style="flex:2;min-width:160px"><label for="lbP">Penulis / sumber</label><input id="lbP" name="author" maxlength="80"></div></div>
      <div class="row"><div><label for="lbC">Kategori</label><select id="lbC" name="category">${L.categories.map((c) => `<option>${esc(c)}</option>`).join('')}</select></div>
        <div><label for="lbM">Mata pelajaran</label><input id="lbM" name="subject" maxlength="60" value="${esc(mp)}" placeholder="Opsional"></div>
        <div><label for="lbK">Tampil untuk kelas</label><select id="lbK" name="classroom_id"><option value="">Semua kelas</option>${classes.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join('')}</select></div></div>
      <div class="row"><div style="flex:3;min-width:200px"><label for="lbD">Deskripsi singkat</label><input id="lbD" name="description" maxlength="200" placeholder="Opsional"></div></div>
      <div class="row"><div style="flex:2;min-width:200px"><label for="lbF">Berkas (PDF / JPG / PNG)</label><input id="lbF" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></div>
        <div style="flex:3;min-width:200px"><label for="lbU">atau tautan (https://…)</label><input id="lbU" name="url" type="url" inputmode="url" placeholder="https://drive.google.com/…"></div></div>
      <div class="row" style="align-items:end"><div style="flex:3;min-width:220px"><label for="lbA">Akses berkas</label><select id="lbA" name="allow_download">
          <option value="0">Hanya baca di aplikasi (disarankan)</option><option value="1">Boleh diunduh (ber-watermark)</option></select></div>
        <div style="flex:1;min-width:120px"><label for="lbL">Batas unduh / hari</label><input id="lbL" name="download_limit" type="number" min="1" max="20" value="3"></div>
        <button class="btn nf">Tambahkan</button></div></form>
    <div class="card"><b>Koleksi MP-Library</b><div style="margin-top:10px">${table(['Judul', 'Kategori', 'Mapel', 'Untuk kelas', 'Format', 'Akses', 'Pengunggah', 'Dibuka siswa', ''],
      L.items.map((x) => [`<b>${esc(x.title)}</b>${x.author ? `<div class="mu">${esc(x.author)}</div>` : ''}`, esc(x.category), esc(x.subject || '-'), esc(x.classroom?.name || 'Semua kelas'),
        esc(x.type_label) + (x.file_size ? ` <span class="mu">${fsz(x.file_size)}</span>` : ''), accessPill(x), esc(x.uploader), x.reads,
        `<div style="display:flex;gap:4px;flex-wrap:wrap;min-width:150px"><button class="btn o sm" type="button" data-open="${x.id}">Buka</button>${x.can_delete ? `${x.type !== 'link' ? `<button class="btn o sm" type="button" data-pol="${x.id}">Akses</button>` : ''}<button class="btn o sm" type="button" data-log="${x.id}">Log</button><button class="btn o sm" type="button" data-del="${x.id}">Hapus</button>` : ''}</div>`]),
      'Belum ada koleksi. Tambahkan bahan bacaan pertama di atas.')}</div></div>
    <div class="card" id="lba"></div>`;
  $('#lf', el).onsubmit = (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    if (!f.get('file')?.size) f.delete('file');
    if (!f.get('url')) f.delete('url');
    busy($('button.btn:not(.o)', e.target), async () => { const r = await api('library', { method: 'POST', form: f }); toast(r.message); render(); });
  };
  const item = (id) => L.items.find((i) => i.id === +id);
  $$('[data-open]', el).forEach((b) => (b.onclick = () => openLib(b, item(b.dataset.open))));
  $$('[data-del]', el).forEach((b) => (b.onclick = () => { if (confirm('Hapus bahan bacaan ini dari MP-Library?')) busy(b, async () => { await api('library/' + b.dataset.del, { method: 'DELETE' }); toast('Dihapus.'); render(); }); }));
  $$('[data-pol]', el).forEach((b) => (b.onclick = () => {
    const x = item(b.dataset.pol);
    dialog('Akses: ' + x.title, `<form id="pf"><p class="ket mu">Semua pembaca melihat watermark nama, NIS/peran, sekolah, waktu, dan kode jejak. Setiap pembukaan dan unduhan tercatat di log audit.</p>
      <label><input type="radio" name="dl" value="0" ${x.allow_download ? '' : 'checked'}> <b>Hanya baca di aplikasi</b><div class="ket mu" style="margin:2px 0 8px 24px">Tidak ada tombol unduh. Disarankan untuk modul dan buku.</div></label>
      <label><input type="radio" name="dl" value="1" ${x.allow_download ? 'checked' : ''}> <b>Boleh diunduh</b><div class="mu" style="margin:2px 0 8px 24px">Berkas unduhan dicap watermark di setiap halaman.</div></label>
      <label for="pl2">Batas unduh per orang per hari</label><input id="pl2" name="limit" type="number" min="1" max="20" value="${x.download_limit || 3}">
      <div class="row" style="margin-top:12px"><button class="btn nf">Simpan</button></div></form>`, (d) => {
      $('#pf', d).onsubmit = (e) => {
        e.preventDefault();
        busy($('button', e.target), async () => {
          const r = await api('library/' + x.id + '/policy', { method: 'PUT', body: { allow_download: e.target.dl.value === '1', download_limit: +e.target.limit.value || 3 } });
          toast(r.message); d.close(); render();
        });
      };
    });
  }));
  $$('[data-log]', el).forEach((b) => (b.onclick = () => { auditCard($('#lba', el), { item: b.dataset.log, title: item(b.dataset.log).title }); $('#lba', el).scrollIntoView({ behavior: 'smooth' }); }));
  auditCard($('#lba', el), {});
}

/** Log audit & keamanan MP-Library: admin semua koleksi, guru koleksi miliknya. */
async function auditCard(box, f) {
  const qs = new URLSearchParams();
  if (f.item) qs.set('item', f.item);
  if (f.trace) qs.set('trace', f.trace);
  if (f.suspicious) qs.set('suspicious', '1');
  box.innerHTML = '<b>Log audit & keamanan</b><p class="mu">Memuat…</p>';
  let A;
  try { A = await api('library-audit?' + qs); } catch (x) { box.innerHTML = `<b>Log audit & keamanan</b><div class="alert er">${esc(x.message)}</div>`; return; }
  const s = A.summary;
  box.innerHTML = `<div class="row" style="justify-content:space-between;align-items:center"><div><b>Log audit & keamanan</b><div class="mu">${f.item ? 'Koleksi: ' + esc(f.title || '') : isAdmin() ? 'Semua koleksi sekolah' : 'Koleksi yang kamu unggah'} · 7 hari terakhir</div></div>
      <a class="btn o sm nf" href="/api/library-audit/export?${qs}">${ti('download')} Ekspor Excel</a></div>
    <div class="gr" style="margin:10px 0"><div class="card"><div class="mu">Dibuka</div><div class="big">${s.opens_7d}</div></div><div class="card"><div class="mu">Pembaca unik</div><div class="big">${s.readers_7d}</div></div>
      <div class="card"><div class="mu">Unduhan</div><div class="big">${s.downloads_7d}</div></div><div class="card"><div class="mu">Percobaan mencurigakan</div><div class="big" style="color:${s.suspicious_7d ? 'var(--er,#dc2626)' : 'inherit'}">${s.suspicious_7d}</div></div></div>
    <form class="row" id="laf" style="align-items:end"><div style="flex:2;min-width:170px"><label for="laT">Lacak kode jejak (dari watermark bocoran)</label><input id="laT" name="trace" maxlength="8" placeholder="Contoh: K7Q2MX9A" value="${esc(f.trace || '')}" style="text-transform:uppercase"></div>
      <label style="flex:none;display:flex;gap:6px;align-items:center"><input type="checkbox" name="sus" ${f.suspicious ? 'checked' : ''}> Hanya mencurigakan</label>
      <button class="btn o nf">Terapkan</button>${f.item || f.trace || f.suspicious ? '<button class="btn o nf" type="button" id="lar">Reset</button>' : ''}</form>
    <div style="margin-top:10px">${table(['Waktu', 'Koleksi', 'Pengguna', 'Peristiwa', 'Kode jejak', 'Keterangan', 'Perangkat'],
      A.logs.map((l) => [fdt(l.at), esc(l.item), `${esc(l.user)} <span class="mu">${esc(l.role)}</span>`, pl(l.label, l.suspicious ? 'er' : l.event === 'download' ? 'wr' : 'mu'),
        l.trace ? `<code>${esc(l.trace)}</code>` : '-', esc(l.detail || '-'), esc(l.device || '-') + (l.ip ? `<div class="mu">${esc(l.ip)}</div>` : '')]),
      'Belum ada aktivitas tercatat.')}</div>`;
  $('#laf', box).onsubmit = (e) => { e.preventDefault(); auditCard(box, { ...f, trace: e.target.trace.value.trim().toUpperCase(), suspicious: e.target.sus.checked }); };
  const rs = $('#lar', box); if (rs) rs.onclick = () => auditCard(box, {});
}

async function libraryStudent(el) {
  const L = await api('library');
  let qtext = '', cat = '', view = 'all';
  el.innerHTML = hdr('MP-Library', 'Perpustakaan digital sekolah. Bahan bacaan ditambahkan guru dan admin untuk kelasmu', '', true) + `
    <div class="gr"><div class="card"><div class="mu">Koleksi untukmu</div><div class="big">${L.stats.total}</div></div>
      <div class="card"><div class="mu">Sudah kamu buka</div><div class="big" id="lbo">${L.stats.opened}</div></div>
      <div class="card"><div class="mu">Tersimpan</div><div class="big" id="lbf">${L.stats.favorites}</div></div></div>
    <div class="card"><div class="row" style="align-items:end">
      <div style="flex:3;min-width:200px"><label for="lbS">Cari bacaan</label><input id="lbS" type="search" placeholder="Judul, penulis, atau mapel"></div>
      <div style="flex:2;min-width:160px"><label for="lbC">Kategori</label><select id="lbC"><option value="">Semua kategori</option>${L.categories.map((c) => `<option>${esc(c)}</option>`).join('')}</select></div>
      <div style="flex:none">${tabs([['all', 'Semua'], ['fav', 'Tersimpan']], 'all')}</div></div></div>
    <div id="lbL"></div>`;
  const draw = () => {
    const t = qtext.toLowerCase().trim();
    const R = L.items.filter((x) => (view !== 'fav' || x.favorite) && (!cat || x.category === cat) && (!t || [x.title, x.author, x.subject, x.description, x.category].join(' ').toLowerCase().includes(t)));
    $('#lbL', el).innerHTML = R.length ? '<div class="fg">' + R.map((x) => `<div class="card book">
        <div class="chips">${pl(x.category, 'mu')}${x.subject ? pl(x.subject, 'mu') : ''}${x.opened ? pl('Sudah dibuka', 'ok') : ''}</div>
        <b class="bt">${esc(x.title)}</b>${x.author ? `<div class="mu">${esc(x.author)}</div>` : ''}${x.description ? `<div class="mu">${esc(x.description)}</div>` : ''}
        <div class="mu" style="font-size:12px">Oleh ${esc(x.uploader)} · ${esc(x.type_label)}${x.classroom ? ' · kelas ' + esc(x.classroom.name) : ''}${x.type !== 'link' ? ' · ' + (x.allow_download ? 'boleh diunduh' : 'hanya baca') : ''}</div>
        <div class="row" style="gap:6px;margin-top:auto"><button class="btn sm nf" type="button" data-open="${x.id}">${x.type === 'link' ? 'Buka tautan' : 'Baca'}</button>
          <button class="btn o sm nf" type="button" data-fav="${x.id}" aria-pressed="${x.favorite}">${x.favorite ? '★ Tersimpan' : '☆ Simpan'}</button></div></div>`).join('') + '</div>'
      : `<div class="card">${empty(L.items.length ? 'Tidak ada yang cocok' : 'Belum ada koleksi', L.items.length ? 'Coba kata kunci, kategori, atau tab lain.' : 'Guru dan admin belum menambahkan bahan bacaan untuk kelasmu.')}</div>`;
    $$('[data-open]', el).forEach((b) => (b.onclick = () => {
      const x = L.items.find((i) => i.id === +b.dataset.open);
      openLib(b, x, () => { if (!x.opened) { x.opened = true; $('#lbo', el).textContent = L.items.filter((i) => i.opened).length; draw(); } });
    }));
    $$('[data-fav]', el).forEach((b) => (b.onclick = () => busy(b, async () => {
      const r = await api('library/' + b.dataset.fav + '/favorite', { method: 'POST' });
      L.items.find((i) => i.id === +b.dataset.fav).favorite = r.favorite; $('#lbf', el).textContent = L.items.filter((i) => i.favorite).length; toast(r.message); draw();
    })));
  };
  $('#lbS', el).oninput = (e) => { qtext = e.target.value; draw(); };
  $('#lbC', el).onchange = (e) => { cat = e.target.value; draw(); };
  $$('[data-tab]', el).forEach((b) => (b.onclick = () => { view = b.dataset.tab; $$('[data-tab]', el).forEach((x) => { x.classList.toggle('on', x === b); x.setAttribute('aria-selected', x === b); }); draw(); }));
  draw();
}

// ══════════════════════════ CBT ══════════════════════════
// Modul terpisah (cbt.js), dimuat saat menu CBT dibuka.
const CBT_V = new URL(import.meta.url).search;
const cbt = async (el, q) => (await import('./cbt.js' + CBT_V)).cbtStaff(el, q);
const cbtStudent = async (el, q) => (await import('./cbt.js' + CBT_V)).cbtStudent(el, q);

// ══════════════════════════ LEGER RAPOR ══════════════════════════
const SHEETS = [['data', 'DATA'], ['capaian', 'CAPAIAN MATERI'], ['nilai', 'nilai'], ['koku', 'KOKURIKULER'], ['raport', 'RAPORT']];
const MODE = { predikat: 'Capaian dari predikat nilai (≥90 sangat baik · ≥80 baik · ≥70 cukup) + teks capaian materi', per_siswa: 'Capaian per siswa: sangat dipahami / belum dipahami' };
const KOKU = ['Sangat Baik', 'Baik', 'Cukup', 'Perlu Bimbingan'];
const num = (v) => v === null || v === undefined ? '' : String(v).replace('.', ',');

/** Ekstrakurikuler (kiriman koordinator) & ketidakhadiran (rekap absensi, bisa dikoreksi wali kelas). */
function legerExtraCard(L, classroomId) {
  const st = L.structure, ed = L.editable, E = L.ekskul || [], A = L.attendance || {}, link = L.extras_linked || [];
  const free = st.extracurriculars.map((n, j) => [n, j]).filter(([, j]) => !link.includes(j));
  const late = A.available && A.since && (new Date(A.since) - new Date(A.from)) / 864e5 > 31;
  const status = E.length ? `<div class="card"><b>Kiriman nilai ekskul</b><p class="ket mu" style="margin:4px 0 10px">Koordinator mengirim predikat dan nilainya langsung masuk rapor.</p>
      <div class="krt krt-s">${table(['Ekskul', 'Koordinator', 'Status', ''], E.map((e) => [`<b>${esc(e.column || e.name)}</b>`, esc(e.teacher || 'Belum ada koordinator'),
        !e.teacher ? pl('Diisi wali kelas', 'mu') : !e.column ? pl('Nama tidak ada di master leger', 'er') : e.sent >= e.members ? pl(`Masuk rapor · ${tm(e.sent_at)}`, 'ok') : pl(e.sent ? `${e.sent} dari ${e.members} siswa masuk` : 'Belum dikirim', 'wr'),
        e.teacher && e.sent < e.members ? `<button class="btn o sm" type="button" data-ekr="${e.id}">Ingatkan</button>` : '']))}</div></div>` : '';
  const chips = (r, i) => `<div class="lg-ch">${st.extracurriculars.map((n, j) => !r.extras[j] ? '' : (r.extras_sent || []).includes(j) ? `<span class="pl ok" title="Dari koordinator">${esc(n)}: ${esc(r.extras[j])}</span>`
      : `<span class="pl mu" title="Diisi wali kelas">${esc(n)}: ${esc(r.extras[j])}${ed ? ` <button type="button" class="lg-x" data-exd="${i}" data-j="${j}" aria-label="Hapus ${esc(n)} ${esc(r.student.name)}">×</button>` : ''}</span>`).join('')}
    ${ed && free.length ? `<select class="lg-add" data-exa="${i}" aria-label="Tambah ekskul ${esc(r.student.name)}"><option value="">+ Isi manual</option>${free.map(([n, j]) => `<optgroup label="${esc(n)}">${['A', 'B', 'C', 'D'].map((g) => `<option value="${j}|${g}">${esc(n)}: ${g}</option>`).join('')}</optgroup>`).join('')}</select>` : ed || r.extras.some(Boolean) ? '' : '<span class="mu">-</span>'}</div>`;
  const cell = (r, i, j) => { const m = r.absences_manual[j], a = r.absences_auto?.[j]; return `<input class="ns" data-hd="${i}" data-j="${j}" value="${m ?? a ?? ''}" inputmode="numeric" maxlength="3" ${ed ? '' : 'disabled'} aria-label="${['Sakit', 'Izin', 'Tanpa keterangan'][j]} ${esc(r.student.name)}"><span class="lg-rk" data-rk="${i}-${j}">${rekapNote(m, a)}</span>`; };
  return status + `<div class="card"><b>Ekstrakurikuler dan ketidakhadiran</b>
    <p class="ket mu" style="margin:4px 0 10px">Jumlah hari terisi otomatis dari rekap absensi semester ini${A.since ? ' sejak <b>' + fd(A.since) + '</b>' : ''}. Ketik angka lain untuk mengoreksi; kosongkan kotak untuk kembali ke rekap.${free.length ? ' <b>Isi manual</b> hanya untuk ekskul yang tidak punya koordinator.' : ''}</p>
    ${!A.available ? `<div class="alert wr" style="margin-bottom:10px">Belum ada rekap absensi semester ini. Isi jumlah hari secara manual; kotak kosong tercetak 0 hari di rapor.</div>` : late ? `<div class="alert wr" style="margin-bottom:10px">Absensi di aplikasi baru tercatat sejak ${fd(A.since)}. Ketidakhadiran sebelum tanggal itu belum terhitung, jadi tambahkan dari catatan sekolah.</div>` : ''}
    <div class="krt krt-w">${table(['No', 'Nama', 'Ekstrakurikuler', 'Sakit', 'Izin', 'Tanpa ket.'], L.rows.map((r, i) => [i + 1, `<b>${esc(r.student.name)}</b>`, chips(r, i), cell(r, i, 0), cell(r, i, 1), cell(r, i, 2)]))}</div></div>`;
}
const rekapNote = (m, a) => a === undefined || a === null || m === null || m === undefined || m === a ? '' : `rekap ${a}`;

function bindLegerExtra(box, L, classroomId, save) {
  const rows = L.rows;
  $$('[data-ekr]', box).forEach((b) => (b.onclick = () => busy(b, async () => { const r = await api(`leger/classes/${classroomId}/ekskul/${b.dataset.ekr}/remind`, { method: 'POST' }); toast(r.message); })));
  const ex = async (i, j, v) => { const r = rows[i]; r.extras[j] = v; await save(r, { extras: r.extras }); render(); };
  $$('[data-exa]', box).forEach((s) => (s.onchange = () => { const [j, g] = s.value.split('|'); if (g) ex(+s.dataset.exa, +j, g); }));
  $$('[data-exd]', box).forEach((b) => (b.onclick = () => ex(+b.dataset.exd, +b.dataset.j, '')));
  $$('[data-hd]', box).forEach((t) => {
    const i = +t.dataset.hd, j = +t.dataset.j, r = rows[i], a = r.absences_auto?.[j];
    t.onchange = () => {
      const v = t.value.trim();
      if (v !== '' && !(/^\d{1,3}$/.test(v) && +v <= 366)) { t.classList.add('bad'); toast('Isi angka hari 0 sampai 366.', true); return; }
      const m = v === '' || +v === a ? null : +v; // sama dengan rekap → tetap mengikuti rekap
      r.absences_manual[j] = m; r.absences[j] = m ?? a ?? 0; t.value = m ?? a ?? '';
      $(`[data-rk="${i}-${j}"]`, box).textContent = rekapNote(m, a);
      save(r, { absences: r.absences_manual }, t);
    };
    t.onkeydown = (e) => { if (e.key === 'Enter') { const n = $(`[data-hd="${i + 1}"][data-j="${j}"]`, box); if (n) { n.focus(); n.select(); } else t.blur(); } };
  });
}

async function legerSheet(box, classroomId, q) {
  const L = await api('leger/classes/' + classroomId);
  const st = L.structure, ed = L.editable, sh = q.sh || 'nilai', rows = L.rows, PR = L.promotion || null, PRL = PR ? (PR.final ? ['Lulus', 'Tidak Lulus'] : ['Naik ke Kelas ' + PR.to, 'Tinggal di Kelas ' + PR.from]) : null;
  const pred = st.mode === 'predikat';
  const I = L.integration, LK = new Map((I?.columns || []).map((c) => [c.index, c])), PV = I?.preview || {};
  const intCard = I && I.columns.length ? legerIntegrationCard(L, classroomId) : '';
  const flow = `<p class="mu" style="margin:4px 0 12px">${ti('file-spreadsheet')} Master ${st.grade ? 'tingkat <b>' + esc(st.grade) + '</b>' : 'sekolah'} · ${esc(st.master_name || st.source)} · ${esc(MODE[st.mode] || '')}. ${ed ? 'Perubahan tersimpan otomatis.' : 'Tampilan baca saja.'}</p>`;
  const save = async (r, body, input) => {
    try {
      const x = await api(`leger/classes/${classroomId}/students/${r.student.id}`, { method: 'PUT', body });
      x.ranks.forEach((k) => { const a = $(`#av${k.id}`, box), s = $(`#sm${k.id}`, box), rk = $(`#rk${k.id}`, box); if (a) a.textContent = k.average ?? '-'; if (s) s.textContent = k.sum ?? '-'; if (rk) rk.textContent = k.rank ?? '-'; });
      input?.classList.remove('bad');
    } catch (e) { toast(e.message, true); input?.classList.add('bad'); }
  };
  let body = '';
  if (!rows.length) body = `<div class="card">${empty('Kelas ini belum punya siswa.')}</div>`;
  else if (sh === 'data') {
    body = `<div class="card">${table(['Data', 'Isi'], [['Sekolah', esc(L.school.name)], ['Alamat', esc(L.school.address || '-')], ['Kelas', esc(L.classroom.name)], ['Fase', L.classroom.phase],
      ['Semester', esc(L.settings.semester)], ['Tahun ajaran', esc(L.settings.year)], ['Wali kelas', esc(L.homeroom || '-')], ['Kepala sekolah', esc(L.settings.principal_name || '-')]])}</div>
      <div class="card"><b>Siswa kelas ${esc(L.classroom.name)}</b><div style="margin-top:10px">${table(['No', 'NISN', 'Nama'], rows.map((r, i) => [i + 1, esc(r.student.nisn || r.student.nis || '-'), esc(r.student.name)]))}</div></div>`;
  } else if (sh === 'capaian') {
    const m = Math.min(+(q.m || 0), st.subjects.length - 1);
    body = `<div class="card"><div class="row" style="align-items:end"><div style="max-width:380px"><label for="lgm">Mata pelajaran</label><select id="lgm">${st.subjects.map((s, j) => `<option value="${j}" ${j === m ? 'selected' : ''}>${j + 1}. ${esc(s.name)}</option>`).join('')}</select></div>
      ${ed ? '<button class="btn o nf" id="lgall" type="button">Terapkan teks siswa pertama ke semua</button>' : ''}</div>
      ${pred ? `<p class="ket mu" style="margin-top:8px">Rapor menulis: <i>"Mencapai kompetensi dengan sangat baik/baik/cukup baik… dalam hal [capaian materi] [perlu peningkatan]"</i> sesuai nilai akhir. Teks bawaan dari master tingkat ${esc(st.grade || '')}; ubah per siswa bila perlu.</p>` : ''}
      <div style="margin-top:12px">${table(['No', 'Nama', pred ? 'Capaian materi' : 'Sangat dipahami', pred ? 'Perlu peningkatan' : 'Belum dipahami'], rows.map((r, i) => [i + 1, esc(r.student.name),
        `<textarea rows="3" data-cp="${i}" data-z="0" ${ed ? '' : 'disabled'}>${esc(r.competencies[m][0])}</textarea>`, `<textarea rows="3" data-cp="${i}" data-z="1" ${ed ? '' : 'disabled'}>${esc(r.competencies[m][1])}</textarea>`]))}</div></div>`;
    setTimeout(() => {
      $('#lgm', box).onchange = (e) => go('leger', { ...S.query, sh: 'capaian', m: e.target.value });
      $$('[data-cp]', box).forEach((t) => (t.onchange = () => { const r = rows[+t.dataset.cp]; r.competencies[m][+t.dataset.z] = t.value; save(r, { competencies: r.competencies }, t); }));
      const all = $('#lgall', box); if (all) all.onclick = () => busy(all, async () => { const x = await api(`leger/classes/${classroomId}/apply-competency`, { method: 'POST', body: { subject: m } }); toast(x.message); render(); });
    });
  } else if (sh === 'nilai') {
    const short = (s) => s.length > 18 ? s.slice(0, 17) + '…' : s;
    body = intCard + `<div class="card"><b>Nilai akhir per mata pelajaran</b><p class="ket mu" style="margin:4px 0 10px">Isi 0 sampai 100. Rata-rata, jumlah, dan ranking dihitung otomatis.${LK.size ? ` Kolom bertanda ${ti('lock')} terisi dari Daftar Nilai guru setelah diterima (angka abu-abu miring = pratinjau, belum dihitung).` : ''}</p>
      ${table(['No', 'Nama', ...st.subjects.map((s, j) => `<span title="${esc(s.name)} · ${esc(s.group)}">${j + 1}. ${esc(short(s.name))}</span>${LK.has(j) ? ` <i class="lg-dot ${LK.get(j).state}" title="${esc(LGS[LK.get(j).state]?.[0] || '')}"></i>` : ''}`), 'Rata-rata', 'Jumlah', 'Rank'], rows.map((r, i) => [i + 1, esc(r.student.name),
        ...st.subjects.map((_, j) => LK.has(j)
          ? (r.scores[j] !== null ? `<span class="lg-cell ok" title="Diterima dari Daftar Nilai · terkunci">${num(r.scores[j])}</span>`
            : PV[r.student.id]?.[j] !== undefined ? `<span class="lg-cell pv" title="Pratinjau dari Daftar Nilai guru (belum dikirim/diterima, tidak dihitung)">${num(PV[r.student.id][j])}</span>` : '<span class="lg-cell mu">—</span>')
          : `<input class="ns" data-sc="${i}" data-j="${j}" value="${num(r.scores[j])}" inputmode="decimal" ${ed ? '' : 'disabled'} aria-label="Nilai ${esc(r.student.name)} mapel ${j + 1}">`),
        `<span id="av${r.student.id}">${r.average ?? '-'}</span>`, `<span id="sm${r.student.id}">${r.sum ?? '-'}</span>`, `<b id="rk${r.student.id}">${r.rank ?? '-'}</b>`]))}</div>
      ${legerExtraCard(L, classroomId)}`;
    setTimeout(() => {
      $$('[data-sc]', box).forEach((t) => (t.onchange = () => { const r = rows[+t.dataset.sc]; r.scores[+t.dataset.j] = t.value.trim() === '' ? null : t.value.trim().replace(',', '.'); save(r, { scores: r.scores }, t); }));
      bindLegerExtra(box, L, classroomId, save);
    });
  } else if (sh === 'koku') {
    body = `<div class="card"><b>Kokurikuler & catatan wali kelas</b><p class="ket mu" style="margin:4px 0 10px">Isi nilai kokurikuler 0 sampai 100. Predikat dan deskripsi rapor otomatis: ≥90 Sangat Baik, ≥80 Baik, ≥70 Cukup, di bawahnya Perlu Bimbingan. Catatan wali kelas tercetak di kotak Catatan Wali Kelas.</p>
      ${PR ? `<p class="ket mu" style="margin:-4px 0 10px">Semester genap: kolom <b>Keputusan</b> tercetak di kotak Keputusan di atas tanda tangan wali kelas (pilihan lain dicoret). Bawaan: ${esc(PRL[0])}.</p>` : ''}
      ${table(['No', 'Nama', 'Nilai kokurikuler', 'Catatan wali kelas', ...(PR ? ['Keputusan'] : [])], rows.map((r, i) => [i + 1, esc(r.student.name),
        `<input class="ns" data-ko="${i}" value="${esc(r.co_curricular)}" inputmode="decimal" maxlength="15" style="width:70px" ${ed ? '' : 'disabled'} aria-label="Nilai kokurikuler ${esc(r.student.name)}"> <span class="mu" id="kop${i}">${esc(r.co_predicate || '')}</span>`,
        `<textarea rows="2" data-nt="${i}" maxlength="1000" style="min-width:260px" ${ed ? '' : 'disabled'} aria-label="Catatan wali ${esc(r.student.name)}">${esc(r.note)}</textarea>`,
        ...(PR ? [`<select data-pr="${i}" style="min-width:170px" ${ed ? '' : 'disabled'} aria-label="Keputusan ${esc(r.student.name)}"><option value="naik" ${r.promotion !== 'tinggal' ? 'selected' : ''}>${esc(PRL[0])}</option><option value="tinggal" ${r.promotion === 'tinggal' ? 'selected' : ''}>${esc(PRL[1])}</option></select>`] : [])]))}</div>`;
    setTimeout(() => {
      $$('[data-ko]', box).forEach((t) => (t.onchange = () => { const i = +t.dataset.ko, r = rows[i]; r.co_curricular = t.value.trim().replace(',', '.'); const n = parseFloat(r.co_curricular);
        $('#kop' + i, box).textContent = r.co_curricular === '' || isNaN(n) ? '' : n >= 90 ? 'Sangat Baik' : n >= 80 ? 'Baik' : n >= 70 ? 'Cukup' : 'Perlu Bimbingan'; save(r, { co_curricular: r.co_curricular }, t); }));
      $$('[data-nt]', box).forEach((t) => (t.onchange = () => { const r = rows[+t.dataset.nt]; r.note = t.value.trim(); save(r, { note: r.note }, t); }));
      $$('[data-pr]', box).forEach((t) => (t.onchange = () => { const r = rows[+t.dataset.pr]; r.promotion = t.value; save(r, { promotion: r.promotion }, t); }));
    });
  } else {
    const i = Math.min(+(q.s || 0), rows.length - 1), r = rows[i], nm = esc(r.student.name);
    const notYet = (I?.columns || []).filter((c) => c.state !== 'accepted');
    const ekw = (L.ekskul || []).filter((e) => e.teacher && e.sent < e.members).map((e) => e.column || e.name), noAbs = L.attendance && !L.attendance.available && rows.some((x) => x.absences_manual.some((v) => v === null));
    body = (ekw.length || noAbs ? `<div class="card lg-warn">${ti('alert-triangle')} ${ekw.length ? `<b>Nilai ekskul belum lengkap:</b> ${ekw.map(esc).join(', ')}. ` : ''}${noAbs ? '<b>Ketidakhadiran belum diisi</b> dan tercetak 0 hari.' : ''}</div>` : '') + (notYet.length ? `<div class="card lg-warn">${ti('alert-triangle')} <b>${notYet.length} mapel belum diterima dari Daftar Nilai:</b> ${notYet.map((c) => esc(c.name)).join(', ')}. Rapor yang dicetak sekarang memakai nilai kosong untuk mapel itu.</div>` : '') + `<div class="card"><div class="row" style="align-items:end"><div style="max-width:380px"><label for="lgs">Siswa</label><select id="lgs">${rows.map((x, k) => `<option value="${k}" ${k === i ? 'selected' : ''}>${k + 1}. ${esc(x.student.name)}</option>`).join('')}</select></div>
      <a class="btn nf" href="/rapor/${classroomId}?siswa=${r.student.id}" target="_blank" rel="noopener">${ti('printer')} Cetak rapor siswa ini</a><a class="btn o nf" href="/rapor/${classroomId}" target="_blank" rel="noopener">Cetak semua (${rows.length})</a></div>
      <div class="row" style="margin-top:8px;align-items:center"><span class="mu" style="flex:1;min-width:200px">${ti('id-badge-2')} Halaman identitas (cover) buku rapor:</span><button class="btn o nf" type="button" id="lgbio">Biodata siswa ini</button><a class="btn o nf" href="/biodata/cetak?siswa=${r.student.id}" target="_blank" rel="noopener">${ti('printer')} Cetak biodata</a><a class="btn o nf" href="/biodata/cetak?kelas=${classroomId}" target="_blank" rel="noopener">Cetak biodata semua</a></div></div>
      <div class="card rapor"><div style="text-align:center;margin-bottom:12px"><b>LAPORAN HASIL BELAJAR (RAPOR)</b></div>
        <dl class="rid">${[['Nama Peserta Didik', nm], ['NISN', esc(r.student.nisn || r.student.nis || '-')], ['Sekolah', esc(L.school.name)], ['Kelas / Fase', esc(L.classroom.name) + ' / ' + L.classroom.phase], ['Semester / Tahun Pelajaran', esc(L.settings.semester) + ' / ' + esc(L.settings.year)]].map(([k, v]) => `<dt>${k}</dt><dd>${v}</dd>`).join('')}</dl>
        ${L.groups.map((g, gi) => `<p style="margin:12px 0 6px"><b>${String.fromCharCode(65 + gi)}. ${esc(g.label.toUpperCase())}</b></p><div class="rsub">${g.subjects.map((j) => `<div class="rs"><div class="rs-h"><span>${esc(st.subjects[j].name)}</span><b>${r.scores[j] ?? '-'}</b></div>
          <div class="rs-c">${r.descriptions[j].length ? r.descriptions[j].map(esc).join('<br>') : `<span class="mu">${pred && r.scores[j] === null ? 'Nilai belum diisi.' : 'Capaian belum diisi.'}</span>`}</div></div>`).join('')}</div>`).join('')}
        <p style="margin-top:12px"><b>Kokurikuler</b>${r.co_score !== null ? ` · nilai ${r.co_score}` : ''}<br>${r.co_text ? esc(r.co_text) : '<span class="mu">Belum diisi (tab KOKURIKULER).</span>'}</p>
        <p style="margin-top:12px"><b>Ekstrakurikuler</b><br>${r.extras_text.length ? r.extras_text.map((x) => esc(x.name) + ': ' + esc(x.text)).join('<br>') : '-'}</p>
        <p style="margin-top:8px"><b>Ketidakhadiran</b><br>Sakit ${r.absences[0]} hari · Izin ${r.absences[1]} hari · Tanpa keterangan ${r.absences[2]} hari</p>
        <p style="margin-top:8px"><b>Catatan wali kelas</b><br>${r.note ? esc(r.note) : '<span class="mu">Belum diisi (tab KOKURIKULER).</span>'}</p>
        ${PR ? `<p style="margin-top:8px"><b>Keputusan</b><br>${r.promotion === 'tinggal' ? `<s class="mu">${esc(PRL[0])}</s> / <b>${esc(PRL[1])}</b>` : `<b>${esc(PRL[0])}</b> / <s class="mu">${esc(PRL[1])}</s>`}</p>` : ''}</div>`;
    setTimeout(() => {
      $('#lgs', box).onchange = (e) => go('leger', { ...S.query, sh: 'raport', s: e.target.value });
      $('#lgbio', box).onclick = async () => (await import('./biodata.js' + new URL(import.meta.url).search)).biodataDialog(r.student.id, r.student.name);
    });
  }
  box.innerHTML = flow + tabs(SHEETS, sh) + body;
  bindTabs(box, 'sh');
  bindLegerIntegration(box, classroomId);
}

// ══════════════════════════ INTEGRASI DAFTAR NILAI → LEGER (Skema B) ══════════════════════════
const LGS = { accepted: ['Diterima', 'ok'], sent: ['Dikirim · menunggu', 'wr'], revision: ['Minta revisi', 'wr'], returned: ['Dikembalikan ke guru', 'er'],
  partial: ['Sebagian dikirim', 'wr'], draft: ['Draf · belum dikirim', 'mu'], none: ['Daftar Nilai belum dibuka', 'mu'], manual: ['Isi manual', 'mu'] };
const fdl = (d) => (d ? new Date(d + 'T00:00').toLocaleDateString('id-ID', { weekday: 'short', day: 'numeric', month: 'short' }) : '');
const tm = (iso) => (iso ? new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');

function legerIntegrationCard(L, classroomId) {
  const I = L.integration, rv = L.can_review, sm = I.summary;
  const open = I.columns.filter((c) => c.state !== 'accepted'), done = I.columns.filter((c) => c.state === 'accepted');
  const act = (it) => !rv || !it.submission_id ? (isAdmin() && ['draft', 'none', 'returned'].includes(it.status) ? `<button class="btn o sm" type="button" data-lgr="${classroomId}">Ingatkan</button>` : '')
    : it.status === 'sent' ? `<button class="btn sm" type="button" data-lga="accept" data-id="${it.submission_id}">Terima</button> <button class="btn o sm" type="button" data-lga="return" data-id="${it.submission_id}">Kembalikan</button>`
    : it.status === 'revision' ? `<button class="btn sm" type="button" data-lga="approve-revision" data-id="${it.submission_id}">Setujui revisi</button> <button class="btn o sm" type="button" data-lga="reject-revision" data-id="${it.submission_id}">Tolak</button>` : '';
  const rows = open.flatMap((c) => c.items.map((it, k) => [k ? '' : `<b>${c.index + 1}. ${esc(c.name)}</b>`, `${esc(it.subject)}<br><span class="mu">${esc(it.teacher || '-')}</span>`,
    pl(LGS[it.status][0] + (it.status === 'sent' && it.sent_at ? ' · ' + tm(it.sent_at) : ''), LGS[it.status][1])
      + (it.status === 'revision' && it.reason ? `<br><span class="mu">Alasan: ${esc(it.reason)}</span>` : '') + (it.status === 'returned' && it.note ? `<br><span class="mu">Catatan: ${esc(it.note)}</span>` : ''),
    act(it)]));
  return `<div class="card lg-int"><div class="row" style="align-items:center"><b style="flex:1">Nilai dari Daftar Nilai guru · ${sm.accepted} dari ${sm.linked} mapel diterima</b>
      ${rv && sm.sent ? `<button class="btn nf" type="button" id="lgAll">${ti('check')} Terima semua yang dikirim (${sm.sent})</button>` : ''}</div>
    <div class="lg-bar"><i style="width:${sm.linked ? Math.round((sm.accepted / sm.linked) * 100) : 0}%"></i></div>
    <p class="ket mu" style="margin:0 0 6px">Guru mengirim Nilai Rapor dari Daftar Nilai; ${rv ? 'Bapak/Ibu' : 'wali kelas'} menerima atau mengembalikan dengan catatan. Nilai yang diterima terkunci; perubahan lewat permintaan revisi guru.
      ${I.deadline_send ? `Tenggat kirim guru <b>${fdl(I.deadline_send)}</b>.` : ''} ${I.deadline_print ? `Tenggat cetak rapor <b>${fdl(I.deadline_print)}</b>.` : ''}</p>
    ${rows.length ? table(['Kolom leger', 'Mapel & guru', 'Status', ''], rows) : `<p>${pl('Semua mapel sudah diterima', 'ok')}</p>`}
    ${done.length ? `<details style="margin-top:8px"><summary class="mu">${done.length} mapel sudah diterima</summary><p style="margin:6px 0 0">${done.map((c) => `${pl(c.name, 'ok')} <span class="mu">${c.items.map((i) => esc(i.teacher || '')).join(', ')}</span>`).join('<br>')}</p></details>` : ''}</div>`;
}

function bindLegerIntegration(box, classroomId) {
  const all = $('#lgAll', box);
  if (all) all.onclick = () => busy(all, async () => { const r = await api(`leger/classes/${classroomId}/accept-all`, { method: 'POST' }); toast(r.message); render(); });
  $$('[data-lga]', box).forEach((b) => (b.onclick = () => {
    const a = b.dataset.lga;
    let note = '';
    if (a === 'return' || a === 'reject-revision') { note = prompt(a === 'return' ? 'Catatan untuk guru (wajib), mis. bagian yang perlu diperbaiki:' : 'Alasan menolak revisi (dikirim ke guru):', ''); if (note === null || (a === 'return' && !note.trim())) return; }
    busy(b, async () => { const r = await api(`leger/submissions/${b.dataset.id}/${a}`, { method: 'POST', body: { note } }); toast(r.message); render(); });
  }));
  $$('[data-lgr]', box).forEach((b) => (b.onclick = () => busy(b, async () => {
    const r = await api('leger/remind', { method: 'POST', body: { classroom_id: +b.dataset.lgr } }); toast(r.message);
  })));
}

/** Admin: tenggat, pemetaan mapel per tingkat, pantau pengiriman nilai. */
async function legerIntegrasiAdmin(box, grade, st) {
  const [M, P] = await Promise.all([api('leger/mapping?grade=' + encodeURIComponent(grade || '')), api('leger/monitor?grade=' + encodeURIComponent(grade || ''))]);
  const g = M.grade, HOW = { otomatis: ['otomatis', 'ok'], manual: ['dipilih admin', 'in'], belum: ['belum dipetakan', 'er'], dikecualikan: ['tidak dikirim', 'mu'] };
  const sym = { accepted: '✓', sent: '↑', revision: 'R', returned: '↩', partial: '½', draft: '•', none: '•', manual: '—' };
  box.innerHTML = `<div class="row" style="align-items:center"><b style="flex:1">Integrasi Daftar Nilai → Leger</b>
      <select id="lgiG" style="max-width:160px;flex:none" aria-label="Tingkat">${M.grades.map((x) => `<option ${x === g ? 'selected' : ''} value="${esc(x)}">Tingkat ${esc(x)}</option>`).join('')}</select></div>
    <p class="ket mu" style="margin:4px 0 10px">Guru mengirim <b>Nilai Rapor</b> dari Daftar Nilai; wali kelas menerima atau mengembalikan. Kolom mapel yang terhubung terkunci di leger. Admin memantau, mengingatkan, dan menetapkan tenggat, tanpa mengubah nilai.</p>
    <form id="lgiD" class="row" style="align-items:end"><div><label for="lgd1">Tenggat guru mengirim nilai</label><input id="lgd1" type="date" name="deadline_send" value="${esc(st.deadline_send || '')}"></div>
      <div><label for="lgd2">Tenggat wali kelas mencetak rapor</label><input id="lgd2" type="date" name="deadline_print" value="${esc(st.deadline_print || '')}"></div>
      <button class="btn o nf">Simpan tenggat</button></form>
    <p class="ket mu" style="font-size:12px;margin:6px 0 14px">Pengingat otomatis H-2: guru yang belum mengirim, dan wali kelas yang masih punya mapel belum diterima.</p>
    <details ${M.summary.belum ? 'open' : ''}><summary><b>Pemetaan mapel tingkat ${esc(g)}</b> · ${pl(M.summary.otomatis + ' otomatis', 'ok')} ${M.summary.manual ? pl(M.summary.manual + ' dipilih admin', 'in') : ''} ${M.summary.belum ? pl(M.summary.belum + ' belum', 'er') : ''}</summary>
      <p class="ket mu" style="margin:6px 0">Kiri: nama mapel di Jadwal KBM / Daftar Nilai. Kanan: kolom mapel di master rapor tingkat ${esc(g)}. Beberapa mapel boleh ke satu kolom (mis. PAI & Pendidikan Agama Kristen → Pendidikan Agama; mapel kejuruan → Konsentrasi Keahlian): nilainya digabung per siswa.</p>
      <form id="lgiM">${M.subjects.length ? table(['Mapel di Daftar Nilai', 'Kolom leger', 'Status'], M.subjects.map((x) => [esc(x.subject),
        `<select name="${esc(x.subject)}" aria-label="Kolom leger untuk ${esc(x.subject)}"><option value="">${x.how === 'otomatis' ? 'Otomatis: ' + esc(x.column_name) : x.how === 'belum' ? '— pilih kolom —' : 'Otomatis'}</option>
          ${M.columns.map((c) => `<option value="${esc(c.name)}" ${x.how === 'manual' && x.column === c.index ? 'selected' : ''}>${c.index + 1}. ${esc(c.name)}</option>`).join('')}<option value="-" ${x.how === 'dikecualikan' ? 'selected' : ''}>Tidak dikirim ke leger</option></select>`,
        pl(HOW[x.how][0], HOW[x.how][1])])) : empty('Belum ada mapel di Jadwal KBM untuk tingkat ini.')}
      ${M.subjects.length ? '<button class="btn" style="margin-top:10px">Simpan pemetaan</button>' : ''}</form>
      ${M.columns.some((c) => !c.linked) ? `<p class="mu" style="margin-top:8px">Kolom tanpa mapel (tetap diisi manual wali kelas): ${M.columns.filter((c) => !c.linked).map((c) => esc(c.name)).join(', ')}.</p>` : ''}</details>
    <div class="row" style="align-items:center;margin-top:14px"><b style="flex:1">Pantau pengiriman nilai · tingkat ${esc(g)}</b><button class="btn o nf" type="button" id="lgiR">${ti('bell')} Ingatkan semua yang belum kirim</button></div>
    ${P.classes.length ? `<div class="sc"><table class="lg-mtx"><tr><th>Kelas</th>${P.columns.map((c) => `<th title="${esc(c.name)}">${c.index + 1}</th>`).join('')}<th>Siap</th></tr>
      ${P.classes.map((k) => `<tr><td><b>${esc(k.name)}</b><br><span class="mu">${esc(k.homeroom || 'tanpa wali')}</span></td>${k.cells.map((c, j) => `<td class="m-${c.state}" title="${esc(P.columns[j].name)}: ${esc(LGS[c.state][0])}${c.items.length ? ' · ' + esc(c.items.map((i) => i.subject + ' (' + (i.teacher || '-') + ') ' + LGS[i.status][0]).join('; ')) : ''}">${sym[c.state]}</td>`).join('')}
        <td>${k.linked ? `${k.accepted}/${k.linked}` : '-'}</td></tr>`).join('')}</table></div>
      <div class="lg-leg">${[['accepted', 'Diterima'], ['sent', 'Dikirim, menunggu wali'], ['returned', 'Dikembalikan'], ['revision', 'Minta revisi'], ['partial', 'Sebagian'], ['draft', 'Belum dikirim'], ['manual', 'Isi manual']].map(([k, t]) => `<span><b class="m-${k}">${sym[k]}</b> ${t}</span>`).join('')}</div>
      <p class="mu" style="font-size:12px">Nomor kolom: ${P.columns.map((c) => `${c.index + 1}. ${esc(c.name)}`).join(' · ')}</p>` : empty('Belum ada kelas di tingkat ini.')}`;
  const reload = (gg = g) => legerIntegrasiAdmin(box, gg, st);
  $('#lgiG', box).onchange = (e) => reload(e.target.value);
  $('#lgiD', box).onsubmit = (e) => { e.preventDefault(); busy($('button', e.target), async () => {
    const f = Object.fromEntries(new FormData(e.target)); const r = await api('leger/settings', { method: 'PUT', body: { semester: st.semester, ...f } });
    st.deadline_send = f.deadline_send; st.deadline_print = f.deadline_print; toast(r.message); }); };
  const mf = $('#lgiM', box);
  if (mf) mf.onsubmit = (e) => { e.preventDefault(); busy($('button', mf), async () => {
    const map = Object.fromEntries($$('select', mf).map((x) => [x.name, x.value]));
    const r = await api('leger/mapping', { method: 'PUT', body: { grade: g, map } }); toast(r.message); reload(); }); };
  $('#lgiR', box).onclick = (e) => busy(e.currentTarget, async () => { const r = await api('leger/remind', { method: 'POST', body: { grade: g } }); toast(r.message); });
}

async function leger(el, q) {
  const D = await api('leger');
  if (!isAdmin()) {
    if (!D.classes.length) { el.innerHTML = hdr('Leger Rapor', 'Master dari admin untuk wali kelas', '', true) + `<div class="card">${empty('Leger rapor hanya untuk wali kelas', 'Admin menetapkan wali kelas di menu Wali Kelas.')}</div>`; return; }
    const c = D.classes.find((x) => String(x.id) === String(q.kelas)) || D.classes[0];
    el.innerHTML = hdr('Leger Rapor', 'Master dari admin untuk kelas yang Anda walikan', D.classes.length > 1 ? `<select id="lgk" style="max-width:200px">${D.classes.map((x) => `<option value="${x.id}" ${x.id === c.id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>` : '')
      + `<p class="mu" style="margin-bottom:10px">Kelas <b>${esc(c.name)}</b>${c.grade ? ' · tingkat ' + esc(c.grade) : ''} · ${esc(D.term)}${c.active ? ' · terdistribusi ' + dt(c.distributed_at) : ''}</p>` + (c.active ? '<div id="lgb"></div>' : `<div class="card">${empty('Belum didistribusikan admin', 'Leger kelas ' + esc(c.name) + ' akan tampil di sini setelah admin mendistribusikannya.')}</div>`);
    const k = $('#lgk', el); if (k) k.onchange = () => go('leger', { kelas: k.value });
    if (c.active) await legerSheet($('#lgb', el), c.id, q);
    return;
  }
  const st = D.settings, dist = D.classes.filter((c) => c.state === 'distributed');
  const STATE = { distributed: ['Terdistribusi', 'ok'], pending: ['Belum', 'wr'], redistribute: ['Perlu distribusi ulang (wali berganti)', 'er'], no_homeroom: ['Belum ada wali', 'mu'] };
  const mon = dist.find((c) => String(c.id) === String(q.kelas)) || dist[0];
  el.innerHTML = hdr('Leger Rapor', 'Master rapor per tingkat, didistribusikan ke guru wali kelas sesuai tingkat kelasnya', '', true) + `
    <div class="two">
      <div class="card"><b>Master umum sekolah</b><p class="ket mu" style="margin:4px 0 10px">Dipakai tingkat yang belum punya master sendiri.</p>
        <p>📗 ${D.structure.subjects.length} mata pelajaran · ${D.structure.extracurriculars.length} ekstrakurikuler <span class="mu">(${esc(D.structure.source)})</span></p>
        <form class="row" id="lmf" style="margin-top:10px"><div><label for="lmfile">Ganti master umum (.xlsx)</label><input id="lmfile" name="file" type="file" accept=".xlsx" required></div><button class="btn o nf">Unggah</button></form>
        ${st.master_name ? '<button class="linkbtn" id="lmreset" type="button" style="margin-top:8px">Kembali ke struktur bawaan</button>' : ''}</div>
      <form class="card" id="lsf"><b>Periode & penandatangan</b>
        <div class="row"><div><label for="lsm">Semester</label><select id="lsm" name="semester">${['Gasal', 'Genap'].map((x) => `<option ${x === st.semester ? 'selected' : ''}>${x}</option>`).join('')}</select></div>
          <div><label for="lta">Tahun ajaran</label><input id="lta" name="year" value="${esc(st.year)}" readonly aria-readonly="true" title="Diganti lewat menu Tahun Ajaran"></div></div>
        <div class="row"><div><label for="lks">Kepala sekolah</label><input id="lks" name="principal_name" value="${esc(st.principal_name)}" maxlength="120"></div>
          <div><label for="lnip">NIP</label><input id="lnip" name="principal_nip" value="${esc(st.principal_nip)}" maxlength="40"></div>
          <div><label for="lct">Kota (tanggal rapor)</label><input id="lct" name="city" value="${esc(st.city)}" maxlength="60" placeholder="Kab. Banyumas"></div>
          <div><label for="ltg">Tanggal rapor</label><input id="ltg" name="report_date" value="${esc(st.report_date || '')}" maxlength="40" placeholder="kosong = hari cetak"></div></div>
        <button class="btn" style="margin-top:12px">Simpan pengaturan</button>
        <p class="ket mu" style="margin-top:8px">Semester berlaku untuk semua modul (Leger, Daftar Nilai, CBT). Mengganti semester membuka leger baru; leger lama tetap tersimpan. Tahun ajaran diganti lewat <a href="${window.MP.BOOT?.portal?.year || '/tahun-ajaran'}">Tahun Ajaran</a>.</p></form>
    </div>
    <div class="card"><b>Master rapor per tingkat</b>
      <p class="ket mu" style="margin:4px 0 10px">Unggah master rapor tiap tingkat (mis. MASTER RAPOR KELAS X.xlsx). Wali kelas otomatis memakai master tingkat kelasnya. Format dikenali: <b>leger · Capaian Materi · RAPOR</b> (capaian dari predikat nilai) atau <b>DATA · CAPAIAN MATERI · NILAI · RAPORT</b> (capaian per siswa). Mengganti master tidak menghapus nilai: isian dicocokkan menurut nama mapel.</p>
      ${table(['Tingkat', 'Master', 'Isi', 'Kelas & wali', ''], (D.grades || []).map((g) => [`<b>${esc(g.grade)}</b>`,
        g.own ? `${esc(g.master_name)}<br><span class="mu">diunggah ${dt(g.master_uploaded_at)}</span>` : `<span class="mu">${esc(g.source)}</span>`,
        `${g.subjects.length} mapel · ${g.extracurriculars.length} ekskul<br><span class="mu">${g.mode === 'predikat' ? 'capaian dari predikat' : 'capaian per siswa'}</span>
         <details><summary class="mu">Lihat mapel</summary>${[...new Set(g.subjects.map((x) => x.group))].map((grp) => `<p style="margin:6px 0 2px"><b>${esc(grp)}</b></p><ol style="margin:0;padding-left:18px">${g.subjects.filter((x) => x.group === grp).map((x) => `<li>${esc(x.name)}</li>`).join('')}</ol>`).join('')}</details>`,
        `${g.classes} kelas · ${g.homerooms} berwali<br>${g.distributed ? pl(g.distributed + ' terdistribusi', 'ok') : pl('belum didistribusi', 'wr')}`,
        `<div class="row" style="gap:6px;flex-wrap:nowrap"><label class="btn o sm" style="cursor:pointer">${ti('upload')} Unggah<input type="file" accept=".xlsx" data-gup="${esc(g.grade)}" hidden></label>
          ${g.homerooms ? `<button class="btn sm" type="button" data-gds="${esc(g.grade)}">Distribusikan</button>` : ''}
          ${g.own ? `<button class="linkbtn" type="button" data-grs="${esc(g.grade)}">Hapus</button>` : ''}</div>`]))}
    </div>
    <div class="card"><div class="row" style="align-items:center"><b>Distribusi ke wali kelas · ${esc(D.term)}</b><button class="btn nf" id="lgdall" type="button">Distribusikan ke semua wali kelas</button></div>
      <p class="mu" style="margin:4px 0 10px">${D.classes.filter((c) => c.homeroom).length} dari ${D.classes.length} kelas sudah punya wali kelas. Guru non-wali tidak menerima leger.</p>
      ${table(['Kelas', 'Tingkat', 'Wali kelas', 'Siswa', 'Status', ''], D.classes.map((c) => [`<b>${esc(c.name)}</b>`, esc(c.grade || '—'), esc(c.homeroom?.name || '—'), c.students,
        pl(STATE[c.state][0] + (c.state === 'distributed' ? ' ' + dt(c.distributed_at) : ''), STATE[c.state][1]),
        c.homeroom ? (c.state === 'distributed' ? `<button class="btn o sm" type="button" data-wd="${c.id}">Tarik</button>` : `<button class="btn o sm" type="button" data-ds="${c.id}">Distribusikan</button>`) : '']))}</div>
    <div class="card" id="lgint"><p class="mu">Memuat integrasi Daftar Nilai…</p></div>
    <div class="card"><div class="row" style="align-items:center"><b>Pantau leger kelas</b>${dist.length ? `<select id="lgmon" style="max-width:200px;flex:none">${dist.map((c) => `<option value="${c.id}" ${c.id === mon.id ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>` : ''}</div>
      <p class="ket mu" style="margin:4px 0 10px">Nilai diisi wali kelas di portalnya. Untuk kelas tanpa wali, admin dapat menerima nilai dari Daftar Nilai di sini.</p>${dist.length ? '<div id="lgb"></div>' : empty('Belum ada kelas yang didistribusikan.')}</div>`;
  $('#lmf', el).onsubmit = (e) => { e.preventDefault(); busy($('button', e.target), async () => { const r = await api('leger/master', { method: 'POST', form: new FormData(e.target) }); toast(r.message); render(); }); };
  const rs = $('#lmreset', el); if (rs) rs.onclick = () => busy(rs, async () => { const r = await api('leger/master', { method: 'DELETE' }); toast(r.message); render(); });
  $('#lsf', el).onsubmit = (e) => { e.preventDefault(); busy($('button', e.target), async () => { const r = await api('leger/settings', { method: 'PUT', body: Object.fromEntries(new FormData(e.target)) }); toast(r.message); render(); }); };
  $('#lgdall', el).onclick = (e) => busy(e.target, async () => { const r = await api('leger/distribute', { method: 'POST', body: {} }); toast(r.message); render(); });
  $$('[data-ds]', el).forEach((b) => (b.onclick = () => busy(b, async () => { const r = await api('leger/distribute', { method: 'POST', body: { classroom_id: +b.dataset.ds } }); toast(r.message); render(); })));
  $$('[data-wd]', el).forEach((b) => (b.onclick = () => { if (confirm('Tarik leger dari wali kelas ini? Nilai yang sudah diisi tetap tersimpan.')) busy(b, async () => { const r = await api('leger/distribute/' + b.dataset.wd, { method: 'DELETE' }); toast(r.message); render(); }); }));
  $$('[data-gup]', el).forEach((inp) => (inp.onchange = () => { if (!inp.files[0]) return; const f = new FormData(); f.append('file', inp.files[0]); f.append('grade', inp.dataset.gup);
    busy(inp.closest('label'), async () => { const r = await api('leger/master', { method: 'POST', form: f }); toast(r.message); render(); }); }));
  $$('[data-gds]', el).forEach((b) => (b.onclick = () => busy(b, async () => { const r = await api('leger/distribute', { method: 'POST', body: { grade: b.dataset.gds } }); toast(r.message); render(); })));
  $$('[data-grs]', el).forEach((b) => (b.onclick = () => { if (confirm('Hapus master tingkat ' + b.dataset.grs + '? Tingkat ini kembali memakai master umum sekolah. Nilai tetap tersimpan.')) busy(b, async () => { const r = await api('leger/master?grade=' + encodeURIComponent(b.dataset.grs), { method: 'DELETE' }); toast(r.message); render(); }); }));
  const m = $('#lgmon', el); if (m) m.onchange = () => go('leger', { kelas: m.value });
  legerIntegrasiAdmin($('#lgint', el), q.tingkat || '', st).catch((x) => { $('#lgint', el).innerHTML = `<p class="er">${esc(x.message)}</p>`; });
  if (mon) await legerSheet($('#lgb', el), mon.id, q);
}

// ══════════════════════════ WALI KELAS: JADWAL PIKET & JURNAL KELAS ══════════════════════════
function piketGrid(v, { today = 0, me = 0 } = {}) {
  const days = Object.entries(v.days);
  return `<div class="pkt"><div class="pkt-h">JADWAL PIKET</div><div class="sc"><table class="pkg"><tr>${days.map(([d, n]) => `<th class="${+d === today ? 'td' : ''}">${esc(n.toUpperCase())}</th>`).join('')}</tr>
    ${Array.from({ length: v.rows }, (_, i) => `<tr>${days.map(([d]) => { const p = (v.grid[d] || [])[i]; return `<td class="${[+d === today ? 'td' : '', p && p.id === me ? 'me' : ''].join(' ').trim()}">${p ? esc(p.name) + (p.id === me ? ' ★' : '') : ''}</td>`; }).join('')}</tr>`).join('')}</table></div></div>`;
}

async function rosterCard(box, c) {
  const v = await api('rosters/' + c.id);
  const dayOf = {}; Object.entries(v.grid).forEach(([d, L]) => L.forEach((p) => (dayOf[p.id] = d)));
  box.innerHTML = `<div class="row" style="align-items:center"><b>Jadwal piket ${esc(c.name)}</b>
      <button class="btn o nf" type="button" data-act="rand">Susun acak</button><a class="btn o nf" href="/api/rosters/${c.id}/export">${ti('download')} Unduh Excel</a>
      <label class="btn o nf" style="cursor:pointer">${ti('upload')} Impor Excel<input type="file" accept=".xlsx,.csv" hidden data-act="imp"></label></div>
    <p class="mu" style="margin:4px 0 10px">Format FORMAT_JADWAL_PIKET.xlsx (Senin–Jumat). Bila kolom hari berisi nama siswa, jadwal dipakai apa adanya; bila masih kosong, sistem mengisi acak. ${v.note ? '<b>' + esc(v.note) + '</b>' : ''}</p>
    ${piketGrid(v)}
    <details style="margin-top:10px"><summary class="linkbtn" style="font-size:13px">Atur per siswa</summary>
      <div style="margin-top:8px">${table(['NIS', 'Nama', 'Hari piket'], v.students.map((s) => [esc(s.nis), esc(s.name),
        `<select data-sid="${s.id}" aria-label="Hari piket ${esc(s.name)}"><option value="">—</option>${Object.entries(v.days).map(([d, n]) => `<option value="${d}" ${dayOf[s.id] === d ? 'selected' : ''}>${n}</option>`).join('')}</select>`]))}</div>
      <button class="btn" type="button" data-act="save" style="margin-top:10px">Simpan jadwal piket</button></details>`;
  const reload = () => rosterCard(box, c);
  $('[data-act="rand"]', box).onclick = (e) => busy(e.target, async () => { const r = await api(`rosters/${c.id}/random`, { method: 'POST' }); toast(r.message); reload(); });
  $('[data-act="imp"]', box).onchange = (e) => { const f = new FormData(); f.append('file', e.target.files[0]); busy(null, async () => { const r = await api(`rosters/${c.id}/import`, { method: 'POST', form: f }); toast(r.message); reload(); }); };
  $('[data-act="save"]', box).onclick = (e) => busy(e.target, async () => {
    const grid = Object.fromEntries(Object.keys(v.days).map((d) => [d, []]));
    $$('[data-sid]', box).forEach((s) => { if (s.value) grid[s.value].push(+s.dataset.sid); });
    const r = await api('rosters/' + c.id, { method: 'PUT', body: { grid } }); toast(r.message); reload();
  });
}

async function notesCard(box, c) {
  const N = await api('class-notes?classroom_id=' + c.id);
  box.innerHTML = `<b>Jurnal kelas ${esc(c.name)} (diisi pengurus kelas)</b><div style="margin-top:8px">${N.length ? N.slice(0, 20).map((n) => `<div class="note"><div class="row" style="justify-content:space-between;align-items:baseline"><b>${esc(n.author)} · ${esc(n.role)}</b><span class="mu">${fd(n.date)}</span></div><div class="prose">${esc(n.note)}</div></div>`).join('') : empty('Belum ada catatan dari pengurus kelas.')}</div>`;
}

// ══════════════════════════ HALAMAN STAF ══════════════════════════
export function staffPages(base) {
  return {
    async dash(el, q) {
      await base.dash(el, q);
      const d = await api('dashboard').catch(() => null);
      // Dua render beruntun bisa berbalapan: sisipkan sekali saja.
      if (!d || !el.isConnected || $('#tadash', el)) return;
      $('.gr', el)?.insertAdjacentHTML('beforebegin', '<i id="tadash" hidden></i>');
      if (isAdmin() && d.teacher_attendance) {
        const t = d.teacher_attendance, gr = $('.gr', el);
        gr?.insertAdjacentHTML('beforeend', `<div class="card"><div class="mu">Guru sudah masuk kelas</div><div class="big">${t.present ?? 0}/${t.scheduled ?? t.teachers}</div><div class="bar"><i style="width:${t.scheduled ? (t.present / t.scheduled) * 100 : 0}%"></i></div></div>
          <div class="card"><div class="mu">Guru masuk kelas</div><div class="big">${t.entered}/${t.blocks}</div><div class="mu">blok jadwal hari ini</div></div>`);
        gr?.insertAdjacentHTML('afterend', `<div class="card"><div class="row" style="align-items:center"><b>Record absensi guru hari ini</b><a class="btn o nf" href="#/qr?t=guru">Pantau</a></div><div style="margin-top:10px">
          ${table(['Guru', 'Masuk kelas', 'Terlambat', 'Belum', 'Tidak masuk', 'Status'], d.teacher_rows.slice(0, 12).map((x) => [withAvatar(x.teacher.name, x.teacher.photo_url, esc(x.teacher.name)),
            (x.hadir + x.telat) + '/' + x.blocks, x.telat, x.belum, x.tidak, pl(x.state[0], x.state[1])]), 'Belum ada jadwal mengajar hari ini.')}
          ${d.teacher_rows.length > 12 ? `<p class="mu" style="margin-top:6px">dan ${d.teacher_rows.length - 12} guru lainnya di menu Absensi.</p>` : ''}</div></div>`);
      } else if (S.user.role === 'teacher') {
        $('.gr', el)?.insertAdjacentHTML('afterend', `<div class="card"><b>Absensi masuk kelas saya hari ini</b><p style="margin-top:6px">${(() => {
          const c = d.my_class_entry;
          if (!c || !c.total) return '<span class="mu">Tidak ada jadwal mengajar hari ini.</span>';
          const nx = c.next ? ` · Berikutnya jam ke-${c.next.period_start} ${esc(c.next.classroom || '')} (${esc(c.next.from || '')})` : '';
          return `<b style="color:var(${c.done === c.total ? '--ok' : '--wr'})">Masuk kelas ${c.done}/${c.total}</b>${c.telat ? ` · ${c.telat} terlambat` : ''}${nx} · <a href="#/qr?t=guru">Scan QR kelas</a>`;
        })()}</p></div>`);
      }
    },

    async qr(el, q) {
      const t = q.t || (q.kelas ? 'siswa' : 'guru');
      el.innerHTML = hdr('Absensi Masuk Kelas', isAdmin() ? 'Pantau guru masuk kelas sesuai jadwal serta presensi siswa lewat QR' : 'Absen masuk kelas sesuai jadwal mengajar dengan QR kelas, dan presensi siswa')
        + tabs([['guru', isAdmin() ? 'Kehadiran guru' : 'Kehadiran saya'], ['siswa', 'Presensi siswa']], t) + '<div id="qb"></div>';
      $$('[data-tab]', el).forEach((b) => (b.onclick = () => go('qr', { t: b.dataset.tab })));
      const box = $('#qb', el);
      if (t === 'siswa') {
        await base.qr(box, q); // pilihan kelas di halaman lama → #/qr?kelas=… (tetap di tab ini)
        box.querySelector('.hdr')?.firstElementChild?.remove(); // judul sudah ada di atas tab
        return;
      }
      if (isAdmin()) await teacherMonitor(box, q); else await teacherSelf(box);
    },

    async wali(el, q) {
      await base.wali(el, q);
      if (isAdmin() && !q.kelas) return;
      const H = await api('homeroom' + (q.kelas ? '?classroom_id=' + q.kelas : '')).catch(() => ({ classrooms: [] }));
      for (const c of H.classrooms) {
        el.insertAdjacentHTML('beforeend', `<div class="card" data-roster="${c.id}"></div><div class="card" data-notes="${c.id}"></div>`);
        await Promise.all([rosterCard($(`[data-roster="${c.id}"]`, el), c), notesCard($(`[data-notes="${c.id}"]`, el), c)]);
      }
    },

    pembiasaan, cbt, leger,
    library: libraryStaff,
    // Daftar Nilai Sumatif (guru): modul terpisah, dimuat saat dibuka.
    nilai: async (el, q) => (await import('./daftar-nilai.js' + new URL(import.meta.url).search)).daftarNilai(el, q),
  };
}

// ══════════════════════════ HALAMAN SISWA ══════════════════════════
export function studentPages(base) {
  return {
    pembiasaan,
    cbt: cbtStudent,
    library: libraryStudent,

    async struktur(el) {
      const C = await api('my-class');
      el.innerHTML = hdr('Struktur Kelas', 'Kelas ' + esc(C.classroom.name)) + `
        <div class="card"><div class="mu">Wali kelas</div><div class="pp" style="margin-top:8px">${C.homeroom
          ? `${avatar(C.homeroom.name, C.homeroom.photo_url, 'av')}<span><b>${esc(C.homeroom.name)}</b><br><span class="mu">${esc(C.homeroom.subject || '')}</span></span>`
          : '<span class="mu">Belum ditetapkan</span>'}</div></div>
        ${[['inti', 'Pengurus inti'], ['seksi', 'Seksi-seksi']].map(([g, gl]) => `<div class="card"><b>${gl}</b><div class="gr" style="margin-top:10px">${C.officers.filter((o) => (o.group || 'inti') === g).map((o) => `<div class="officer"><div class="mu">${esc(o.label)}</div>
          ${o.name ? `<div class="pp">${avatar(o.name, o.photo_url, 'av')}<span>${esc(o.name)}${o.is_me ? ' <span class="chip">Kamu</span>' : ''}</span></div>` : '<span class="mu">Belum ditetapkan</span>'}</div>`).join('')}</div></div>`).join('')}
        <div class="card"><b>Anggota kelas (${C.members.length})</b><div style="margin-top:10px">${table(['No', 'Nama', 'Jabatan'], C.members.map((m, i) => [i + 1, withAvatar(m.name, m.photo_url, esc(m.name) + (m.is_me ? ' <span class="chip">Kamu</span>' : '')), esc(m.role)]))}</div></div>`;
    },

    async piket(el) {
      const C = await api('my-class'), v = C.roster, today = v.today;
      el.innerHTML = hdr('Jadwal Piket', 'Kelas ' + esc(C.classroom.name) + ' · ' + Object.values(v.days).join(', '))
        + `<div class="card">${v.mine.length ? `<span class="mu">Jadwal piketmu</span> <b>${esc(v.mine.join(', '))}</b>${v.mine.includes(v.days[today]) ? ' <span class="chip">Hari ini giliranmu</span>' : ''}` : '<span class="mu">Kamu belum punya jadwal piket pekan ini.</span>'}</div>`
        + piketGrid(v, { today, me: S.user.student?.id });
    },

    async jkelas(el, q) {
      const t = q.t || 'catatan';
      const C = await api('my-class');
      el.innerHTML = hdr('Jurnal Kelas', 'Catatan kegiatan kelas ' + esc(C.classroom.name)) + tabs([['catatan', 'Catatan pengurus kelas'], ['guru', 'Jurnal mengajar guru']], t) + '<div id="jkb"></div>';
      bindTabs(el, 't');
      const box = $('#jkb', el);
      if (t === 'guru') { await base.jkelas(box, q); box.querySelector('.hdr')?.firstElementChild?.remove(); return; }
      const N = await api('class-notes');
      box.innerHTML = (C.can_write_notes ? `<form class="card" id="jkf"><b>Isi Jurnal Kelas</b><p class="ket mu">Diisi oleh siswa yang menjadi pengurus kelas (${esc(C.my_role)}).</p>
          <label for="jkd">Tanggal</label><input id="jkd" name="date" type="date" value="${todayStr()}" max="${todayStr()}" required>
          <label for="jkn">Kegiatan / catatan kelas</label><textarea id="jkn" name="note" rows="4" maxlength="1500" required placeholder="Tuliskan kegiatan, kondisi kelas, atau catatan penting"></textarea>
          <button class="btn" style="margin-top:10px">Simpan jurnal</button></form>`
        : `<div class="card"><b>Jurnal Kelas</b><p class="ket mu">Jurnal ini hanya dapat diisi oleh pengurus kelas. Kamu tetap dapat melihat catatan kelas.</p></div>`)
        + riw('Riwayat Jurnal Kelas', N.length ? N.length + ' catatan' : '', `${N.length ? N.map((n) => `<div class="note"><div class="row" style="justify-content:space-between;align-items:baseline"><b>${esc(n.author)} · ${esc(n.role)}</b><span class="mu">${fd(n.date)}</span></div><div class="prose">${esc(n.note)}</div></div>`).join('') : `<p class="mu">Belum ada catatan jurnal kelas.</p>`}`);
      const f = $('#jkf', box);
      if (f) f.onsubmit = (e) => { e.preventDefault(); busy($('button', f), async () => { const r = await api('class-notes', { method: 'POST', body: Object.fromEntries(new FormData(f)) }); toast(r.message); render(); }); };
    },

    async tugas(el, q) {
      const F = await api('my-folders');
      const td = todayStr();
      if (!q.f) {
        el.innerHTML = hdr('Tugas-Ku', `${F.pending ? F.pending + ' tugas belum selesai' : 'Semua tugas selesai 🎉'} · satu folder per mata pelajaran`)
          + (F.folders.length ? `<div class="fg">${F.folders.map((f, i) => `<a class="card folder" href="#/tugas?f=${encodeURIComponent(f.name)}"><span class="fi" aria-hidden="true">${ti('folder')}</span><b>${esc(f.name)}</b>
              <span class="mu">${f.tasks.length} tugas · ${f.files.length} berkas</span>${f.pending ? `<span class="pl wr">${f.pending} belum selesai</span>` : f.tasks.length ? '<span class="pl ok">Selesai</span>' : ''}</a>`).join('')}</div>`
            : `<div class="card">${empty('Belum ada folder', 'Folder muncul dari jadwal pelajaran kelasmu.')}</div>`);
        return;
      }
      const f = F.folders.find((x) => x.name === q.f);
      if (!f) return go('tugas');
      const due = (d, t) => pastDue(d, t) ? `<span style="color:var(--er);font-weight:600">Lewat tenggat</span><div class="mu" style="font-size:12px">${dueText(d, t)}</div>` : d === td ? `<b>Hari ini pukul ${(t || '23:59').slice(0, 5).replace(':', '.')}</b>` : dueText(d, t);
      el.innerHTML = `<p style="margin-bottom:10px"><a class="btn o sm" href="#/tugas">← Tugas-Ku</a></p>` + hdr(f.name, 'Tugas dari guru dan berkas yang kamu kumpulkan', '', true) + `
        <div class="card"><b>Tugas dari guru</b><div style="margin-top:10px">${table(['Tugas', 'Tenggat', 'Berkas', 'Nilai', 'Selesai'], f.tasks.map((t) => [
          `<b>${esc(t.title)}</b>${t.description ? `<div class="mu">${esc(t.description)}</div>` : ''}${t.teacher ? `<div class="mu">Guru: ${esc(t.teacher)}</div>` : ''}${t.feedback ? `<div class="tk-fb">${ti('edit')} ${esc(t.feedback)}</div>` : ''}`, due(t.due_date, t.due_time), t.files,
          t.graded ? (t.score !== null ? `<b class="tk-score">${esc(String(t.score).replace('.', ','))}</b>` : '<span class="pl ok">Dinilai</span>') : t.done ? '<span class="mu">Menunggu dinilai</span>' : '<span class="mu">—</span>',
          `<input type="checkbox" data-done="${t.id}" ${t.done ? 'checked' : ''} ${t.graded ? 'disabled' : ''} aria-label="Tandai selesai ${esc(t.title)}" style="width:auto">`]), 'Belum ada tugas dari guru di folder ini.')}</div></div>
        <form class="card" id="tff"><b>Kumpulkan berkas</b><div class="row" style="margin-top:10px">
          <div style="flex:2;min-width:180px"><label for="tft">Untuk tugas</label><select id="tft" name="assignment_id"><option value="">Tanpa tugas (arsip pribadi)</option>${f.tasks.map((t) => `<option value="${t.id}">${esc(t.title)}</option>`).join('')}</select></div>
          <div style="flex:3;min-width:200px"><label for="tfx">File Word, PDF, JPG, atau PNG</label><input id="tfx" name="file" type="file" accept=".doc,.docx,.pdf,.jpg,.jpeg,.png,image/jpeg,image/png,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required></div>
          <button class="btn nf">Unggah</button></div>
          <p class="ket mu" style="margin-top:8px">Berkas untuk tugas tertentu otomatis menandai tugas selesai. Foto dikecilkan otomatis di HP sebelum dikirim (hemat kuota); Word (.docx/.doc) dan PDF maksimal 2 MB.</p></form>
        <div class="card"><b>Berkas saya di folder ini</b><div style="margin-top:10px">${table(['Tanggal', 'Nama berkas', 'Untuk tugas', 'Format', 'Ukuran', ''], f.files.map((x) => [dt(x.created_at), esc(x.name), x.task ? esc(x.task) : '<span class="mu">Tanpa tugas</span>', esc(x.type), fsz(x.size),
          `<a class="btn o sm" href="${esc(x.url)}" target="_blank" rel="noopener">Buka</a> <button class="btn o sm" type="button" data-del="${x.id}">Hapus</button>`]), 'Belum ada berkas di folder ini.')}</div></div>`;
      $$('[data-done]', el).forEach((c) => (c.onchange = async () => {
        try { await api(`assignments/${c.dataset.done}/done`, { method: c.checked ? 'PUT' : 'DELETE' }); toast(c.checked ? 'Ditandai selesai' : 'Tanda selesai dihapus'); } catch (x) { c.checked = !c.checked; toast(x.message, true); }
      }));
      $('#tff', el).onsubmit = (e) => { e.preventDefault(); const fd2 = new FormData(e.target); fd2.append('folder', f.name); if (!fd2.get('assignment_id')) fd2.delete('assignment_id');
        const btn = $('button', e.target); const label = btn.textContent;
        busy(btn, async () => { try {
          const raw = fd2.get('file');
          if (raw && !/^image\//.test(raw.type) && raw.size > 2 * 1048576) throw new Error('Word/PDF maksimal 2 MB. Perkecil berkasnya dulu.');
          if (raw && /^image\/(jpeg|png)$/.test(raw.type)) { btn.textContent = 'Mengecilkan foto…'; const small = await shrinkPhoto(raw); fd2.set('file', small, small.name); btn.textContent = 'Mengunggah…'; }
          const r = await api('assignment-files', { method: 'POST', form: fd2 }); toast(r.message); render();
        } finally { btn.textContent = label; } }); };
      $$('[data-del]', el).forEach((b) => (b.onclick = () => { if (confirm('Hapus berkas ini?')) busy(b, async () => { await api('assignment-files/' + b.dataset.del, { method: 'DELETE' }); toast('Berkas dihapus.'); render(); }); }));
    },
  };
}
