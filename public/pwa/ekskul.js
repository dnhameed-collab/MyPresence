/* MyPresence PWA — Ekstrakurikuler (menu "Ekstrakurikuler" admin & guru, "Ekskul-Ku" siswa).
 * Alur: admin membuat ekskul & menunjuk guru koordinator → guru mengelola anggota, menunjuk pengurus siswa,
 * membuka pertemuan, mengisi jurnal & presensi, memvalidasi, mengisi evaluasi & predikat rapor.
 * Presensi: QR STATIS per ekskul (dicetak), anggota scan sendiri saat pertemuan dibuka / jam jadwal.
 */
const { api, S, $, $$, esc, fd, hdr, empty, toast, dialog, go, render } = window.MP;
const ti = (n) => window.ti(n);
const busy = async (btn, fn) => { if (btn) btn.disabled = true; try { await fn(); } catch (x) { toast(x.message, true); } finally { if (btn) btn.disabled = false; } };
const pill = (t, c) => `<span class="pl ${c}">${esc(t)}</span>`;
const table = (head, rows, emptyText = 'Belum ada data.') => `<div class="sc"><table><tr>${head.map((h) => `<th>${h}</th>`).join('')}</tr>${rows.length
  ? rows.map((r) => `<tr>${r.map((c) => `<td>${c}</td>`).join('')}</tr>`).join('') : `<tr><td colspan="${head.length}" class="mu">${emptyText}</td></tr>`}</table></div>`;
const ST = { H: ['Hadir', 'ok'], I: ['Izin', 'wr'], S: ['Sakit', 'wr'], A: ['Alpa', 'er'] };
const SESS = { dibuka: ['Dibuka', 'ok'], selesai: ['Selesai', 'wr'], tervalidasi: ['Tervalidasi', 'ok'] };
const ROLES = { koordinator: 'Koordinator', wakil: 'Wakil', sekretaris: 'Sekretaris', bendahara: 'Bendahara' };
const pct = (v) => v === null || v === undefined ? '-' : String(v).replace('.', ',') + '%';
const sessPill = (s) => pill(SESS[s.status]?.[0] || s.status, s.status === 'tervalidasi' ? 'ok' : s.status === 'dibuka' ? 'mu' : 'wr');

/** Tautan cetak: buka di tab baru; bila diblokir (mode aplikasi/pop-up), buka di tab ini. */
document.addEventListener('click', (e) => {
  const a = e.target.closest?.('a[data-printlink]'); if (!a) return;
  e.preventDefault();
  const w = window.open(a.href, '_blank');
  if (!w) location.href = a.href;
});

/** Halaman utama (semua peran). ?id= detail ekskul, ?sesi= detail pertemuan. */
export async function ekskulPage(el, q = {}) {
  if (q.sesi) return sessionPage(el, +q.sesi);
  if (q.id) return detailPage(el, +q.id, q.tab || '');
  if (q.view === 'jurnal' && S.user.role === 'admin') return journalsPage(el, q);
  return S.user.role === 'student' ? studentHome(el) : staffHome(el);
}

// ── Admin & guru: daftar ekskul ───────────────────────────────────
async function staffHome(el) {
  const admin = S.user.role === 'admin';
  const D = await api(admin ? 'ekskul-overview' : 'ekskul');
  el.innerHTML = hdr('Ekstrakurikuler', `Tahun ajaran ${esc(D.year)} · semester ${esc(D.semester)}${admin ? '' : ' · ekskul yang Anda koordinatori'}`,
    admin ? `<button class="btn nf" id="ekAdd" type="button">${ti('plus')} Tambah Ekskul</button><button class="btn o nf" id="ekImp" type="button">${ti('file-import')} Impor Excel</button>
      ${D.items.length ? `<a class="btn o nf" href="/ekskul/cetak-qr?print=1" target="_blank" rel="noopener" data-printlink>${ti('printer')} Cetak semua QR</a>` : ''}` : '')
    + (admin ? adminTabs('daftar') : '') + `<div class="gr">
        <div class="card"><div class="mu">Ekskul aktif</div><div class="big">${D.items.filter((x) => x.status === 'aktif').length}</div></div>
        <div class="card"><div class="mu">Anggota</div><div class="big">${D.items.reduce((n, x) => n + x.members, 0)}</div></div>
        <div class="card"><div class="mu">Pertemuan tercatat</div><div class="big">${D.items.reduce((n, x) => n + x.sessions, 0)}</div></div>
        ${admin ? `<div class="card"><div class="mu">Belum divalidasi</div><div class="big">${D.items.reduce((n, x) => n + (x.unvalidated || 0), 0)}</div></div>` : ''}
      </div>
      <div class="card">${D.items.length ? table(['Kode', 'Ekskul', 'Jadwal', 'Guru koordinator', 'Anggota', 'Pertemuan', '% hadir', ...(admin ? ['Evaluasi'] : []), 'Status', ''],
        D.items.map((x) => [esc(x.code), `<b>${esc(x.name)}</b><div class="mu" style="font-size:12px">${esc(x.category || '')}</div>`, esc(x.schedule) + (x.location ? `<div class="mu" style="font-size:12px">${esc(x.location)}</div>` : ''),
          x.teacher ? esc(x.teacher.name) : '<span class="mu">Belum ditunjuk</span>', x.members + (x.quota ? '/' + x.quota : '') + (x.pending ? ` <span class="pl wr">${x.pending} daftar</span>` : ''), x.sessions + (x.unvalidated ? ` <span class="pl wr">${x.unvalidated} belum valid</span>` : ''), pct(x.attendance_percent),
          ...(admin ? [x.has_evaluation ? pill('Ada', 'ok') : pill('Belum', 'mu')] : []),
          pill(x.status === 'aktif' ? 'Aktif' : 'Nonaktif', x.status === 'aktif' ? 'ok' : 'er'),
          `<div class="row" style="flex-wrap:nowrap;gap:6px"><a class="btn sm nf" href="#/ekskul?id=${x.id}">Kelola</a>${admin ? `<button class="btn o sm nf" type="button" data-edit="${x.id}">Edit</button>` : ''}</div>`]))
        : empty(admin ? 'Belum ada ekskul.' : 'Belum ada ekskul yang Anda koordinatori.', admin ? '<p class="ket mu">Tambah satu per satu atau impor sheet "Master Ekskul" dari template Excel.</p>' : '<p class="mu">Admin sekolah menunjuk guru koordinator di menu Ekstrakurikuler.</p>')}</div>
      ${flowCard()}`;
  if (!admin) return;
  $('#ekAdd', el).onclick = () => masterForm(null, D.meta, () => render());
  $('#ekImp', el).onclick = () => importForm(() => render());
  $$('[data-edit]', el).forEach((b) => (b.onclick = () => masterForm(D.items.find((x) => x.id === +b.dataset.edit), D.meta, () => render())));
}

const adminTabs = (on) => `<div class="tabs" role="tablist" style="margin-bottom:12px">${[['daftar', 'Daftar Ekskul', 'users-group', '#/ekskul'], ['jurnal', 'Rekap Jurnal', 'notebook', '#/ekskul?view=jurnal']]
  .map(([k, l, i, h]) => `<a role="tab" href="${h}" class="${k === on ? 'on' : ''}" aria-selected="${k === on}">${ti(i)} ${l}</a>`).join('')}</div>`;

/** Admin: rekap jurnal kegiatan semua ekskul (filter ekskul, bulan, status) + ekspor Excel. */
async function journalsPage(el, q) {
  const qs = new URLSearchParams(Object.fromEntries(['ekskul_id', 'month', 'status'].filter((k) => q[k]).map((k) => [k, q[k]]))).toString();
  const D = await api('ekskul-journals' + (qs ? '?' + qs : ''));
  const sm = D.summary;
  el.innerHTML = hdr('Ekstrakurikuler', `Rekap jurnal kegiatan · tahun ajaran ${esc(D.year)}`, `<a class="btn o nf" href="/api/ekskul-journals/export${qs ? '?' + qs : ''}">${ti('download')} Ekspor Excel</a>`)
    + adminTabs('jurnal') + `<form class="card row" id="jF" style="align-items:end">
      <div><label>Ekskul</label><select name="ekskul_id"><option value="">Semua ekskul</option>${D.ekskul.map((e) => `<option value="${e.id}" ${+q.ekskul_id === e.id ? 'selected' : ''}>${esc(e.name)}</option>`).join('')}</select></div>
      <div><label>Bulan</label><input type="month" name="month" value="${esc(q.month || '')}"></div>
      <div><label>Status</label><select name="status"><option value="">Semua</option>${Object.entries(SESS).map(([k, [l]]) => `<option value="${k}" ${q.status === k ? 'selected' : ''}>${l}</option>`).join('')}</select></div>
      <button class="btn nf" style="flex:none">Tampilkan</button></form>
    <div class="gr"><div class="card"><div class="mu">Pertemuan</div><div class="big">${sm.sessions}</div></div><div class="card"><div class="mu">Tervalidasi</div><div class="big">${sm.validated}</div></div>
      <div class="card"><div class="mu">Jurnal belum diisi</div><div class="big">${sm.empty_journal}</div></div><div class="card"><div class="mu">% hadir</div><div class="big">${sm.tercatat ? pct(Math.round(sm.hadir / sm.tercatat * 1000) / 10) : '-'}</div></div></div>
    <div class="card">${table(['Tanggal', 'Ekskul', 'Pembina', 'Ke-', 'Materi / topik', 'Hasil', 'Hadir', 'Status', ''], D.items.map((s) => [fd(s.date), `<b>${esc(s.ekskul.name)}</b>`, esc(s.teacher || '-'), s.number,
      s.topic ? esc(s.topic) : '<span class="mu">Belum diisi</span>', esc(s.result || ''), `${s.hadir}/${s.tercatat}`, sessPill(s), `<a class="btn o sm nf" href="#/ekskul?sesi=${s.id}">Lihat</a>`]), 'Belum ada jurnal pada filter ini.')}</div>`;
  $('#jF', el).onsubmit = (e) => { e.preventDefault(); const f = Object.fromEntries([...new FormData(e.target)].filter(([, v]) => v)); go('ekskul', { view: 'jurnal', ...f }); };
}

const flowCard = () => `<details class="card"><summary><b>${ti('info-circle')} Alur & hak akses ekskul</b></summary><ol class="mu" style="margin:10px 0 0;padding-left:20px;line-height:1.7">
  <li><b>Admin</b> membuat ekskul (jadwal, lokasi, kuota) dan menunjuk <b>guru koordinator</b>.</li>
  <li><b>Siswa</b> memilih maksimal 3 ekskul di <b>Ekskul-Ku</b>; pendaftaran masuk ke guru pembina untuk di-<b>ACC</b> (atau ditolak).</li>
  <li><b>Guru koordinator</b> meng-ACC pendaftar / menambah anggota langsung, menunjuk <b>pengurus siswa</b> (koordinator, wakil, sekretaris, bendahara) dan memberi izin mencatat bila perlu.</li>
  <li>Cetak <b>QR ekskul</b> (statis). Saat kegiatan, anggota scan sendiri dari HP-nya — diterima bila pertemuan dibuka atau di jam jadwal (30 menit sebelum mulai s.d. selesai).</li>
  <li>Guru/pengurus mengisi <b>jurnal</b> dan menandai Izin/Sakit. Saat ditutup, anggota yang belum presensi otomatis <b>Alpa</b>.</li>
  <li><b>Guru memvalidasi</b> pertemuan (pengganti paraf) → data terkunci. Pengurus siswa tidak bisa memvalidasi.</li>
  <li>Akhir semester: isi <b>evaluasi</b>, lalu isi predikat di tab <b>Nilai Rapor</b> dan tekan <b>Kirim ke rapor</b>. Nilai langsung masuk rapor siswa.</li></ol></details>`;

function masterForm(x, meta, done) {
  const v = x || { status: 'aktif' };
  const opt = (list, cur, blank = '— pilih —') => `<option value="">${blank}</option>` + list.map(([k, l]) => `<option value="${esc(k)}" ${String(cur ?? '') === String(k) ? 'selected' : ''}>${esc(l)}</option>`).join('');
  const d = dialog(x ? 'Edit ' + x.name : 'Tambah ekskul', `<form id="mf">
    <div class="row"><div style="flex:0 1 130px"><label>Kode</label><input name="code" value="${esc(v.code || '')}" placeholder="otomatis" maxlength="20"></div><div><label>Nama ekskul</label><input name="name" value="${esc(v.name || '')}" required maxlength="80" list="mNames" placeholder="Pilih nama dari master leger"><datalist id="mNames">${(meta.leger_names || []).map((n) => `<option value="${esc(n)}">`).join('')}</datalist></div></div>
    <div class="row"><div><label>Kategori</label><select name="category">${opt(meta.categories.map((c) => [c, c]), v.category)}</select></div>
      <div><label>Hari</label><select name="day">${opt(Object.entries(meta.days), v.day, 'Tidak terjadwal')}</select></div></div>
    <div class="row"><div><label>Jam mulai</label><input type="time" name="starts_at" value="${esc(v.starts_at || '')}"></div><div><label>Jam selesai</label><input type="time" name="ends_at" value="${esc(v.ends_at || '')}"></div>
      <div><label>Kuota</label><input type="number" name="quota" min="1" value="${esc(v.quota || '')}" placeholder="bebas"></div></div>
    <label>Lokasi</label><input name="location" value="${esc(v.location || '')}" maxlength="120" placeholder="Mis. Lapangan sekolah">
    <label>Guru koordinator / pembina</label><select name="teacher_id">${opt(meta.teachers.map((t) => [t.id, t.name]), v.teacher?.id, 'Belum ditunjuk')}</select>
    <div class="row"><div><label>Status</label><select name="status"><option value="aktif" ${v.status === 'aktif' ? 'selected' : ''}>Aktif</option><option value="nonaktif" ${v.status === 'nonaktif' ? 'selected' : ''}>Nonaktif</option></select></div>
      <div style="align-self:end"><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="require_wifi" ${v.require_wifi ? 'checked' : ''} style="width:auto"> Scan QR wajib dari WiFi sekolah</label></div></div>
    <label>Catatan</label><input name="notes" value="${esc(v.notes || '')}" maxlength="500">
    <div class="row" style="margin-top:14px"><button class="btn">${ti('check')} Simpan</button>${x ? '<button class="btn o er nf" type="button" id="mDel">Hapus</button>' : ''}</div></form>`);
  $('#mf', d).onsubmit = (e) => {
    e.preventDefault();
    const f = new FormData(e.target), body = {};
    for (const k of ['code', 'name', 'category', 'day', 'starts_at', 'ends_at', 'quota', 'location', 'teacher_id', 'status', 'notes']) body[k] = f.get(k) === '' ? null : f.get(k);
    body.require_wifi = !!f.get('require_wifi');
    busy(e.submitter, async () => { const r = await api(x ? 'ekskul/' + x.id : 'ekskul', { method: x ? 'PUT' : 'POST', body }); toast(r.message); d.close(); done(); });
  };
  const del = $('#mDel', d);
  if (del) del.onclick = () => busy(del, async () => { if (!confirm('Hapus ekskul ' + x.name + '?')) return; const r = await api('ekskul/' + x.id, { method: 'DELETE' }); toast(r.message); d.close(); done(); });
}

function importForm(done) {
  const d = dialog('Impor master ekskul', `<p class="ket mu" style="margin-top:0">Pakai template <b>Ekstrakurikuler MyPresence.xlsx</b>, sheet <b>Master Ekskul</b>. Kolom: Kode, Nama, Kategori, Tahun Ajaran, Hari, Jam Mulai, Jam Selesai, Lokasi, Kuota, Guru Koordinator (nama sesuai Data Guru), Status, Catatan. Kode yang sudah ada akan diperbarui.</p>
    <form id="if"><input type="file" name="file" accept=".xlsx" required><button class="btn" style="margin-top:12px">${ti('upload')} Impor</button></form>`);
  $('#if', d).onsubmit = (e) => { e.preventDefault(); busy(e.submitter, async () => { const r = await api('ekskul-import', { method: 'POST', form: new FormData(e.target) }); toast(r.message); d.close(); done(); }); };
}

// ── Detail ekskul (guru/admin; anggota melihat ringkas) ──────────
async function detailPage(el, id, tab) {
  const D = await api('ekskul/' + id);
  const x = D.item, M = D.can_manage;
  const tabs = [['anggota', 'Anggota & Pengurus', 'users'], ['pertemuan', 'Pertemuan & Jurnal', 'notebook'], ...(M ? [['nilai', 'Nilai Rapor', 'file-spreadsheet'], ['rekap', 'Rekap', 'chart-bar'], ['evaluasi', 'Evaluasi', 'certificate'], ['qr', 'QR Presensi', 'qrcode']] : [])];
  tab = tabs.some((t) => t[0] === tab) ? tab : (D.can_record ? 'pertemuan' : 'anggota');
  const coord = D.members.find((m) => m.role === 'koordinator');
  el.innerHTML = hdr(x.name, `${esc(x.code)} · ${esc(x.schedule)}${x.location ? ' · ' + esc(x.location) : ''} · Pembina: ${x.teacher ? esc(x.teacher.name) : '<i>belum ditunjuk</i>'}${coord ? ' · Koordinator siswa: ' + esc(coord.student.name) : ''}`,
    `<a class="btn o nf" href="#/ekskul">${ti('arrow-left')} Semua ekskul</a>`)
    + `<p class="mu" style="margin:-6px 0 10px">Tahun ajaran ${esc(D.year)} · semester ${esc(D.semester)} · ${D.members.length}${x.quota ? '/' + x.quota : ''} anggota${x.status !== 'aktif' ? ' · ' + pill('Nonaktif', 'er') : ''}</p>
    <div class="tabs" role="tablist" style="margin-bottom:12px">${tabs.map(([k, l, i]) => `<button type="button" role="tab" data-tab="${k}" class="${k === tab ? 'on' : ''}">${ti(i)} ${l}</button>`).join('')}</div><div id="ekBody"></div>`;
  $$('[data-tab]', el).forEach((b) => (b.onclick = () => go('ekskul', { id, tab: b.dataset.tab })));
  const box = $('#ekBody', el), reload = () => detailPage(el, id, tab);
  ({ anggota: membersTab, pertemuan: sessionsTab, nilai: gradesTab, rekap: recapTab, evaluasi: evalTab, qr: qrTab })[tab](box, D, reload);
}

function membersTab(box, D, reload) {
  const M = D.can_manage, id = D.item.id;
  const roleSel = (m) => `<select data-role="${m.member_id}" style="min-width:120px"><option value="">Anggota</option>${Object.entries(ROLES).map(([k, l]) => `<option value="${k}" ${m.role === k ? 'selected' : ''}>${l}</option>`).join('')}</select>`;
  const P = D.pending || [];
  box.innerHTML = (M && P.length ? `<div class="card" style="border-left:4px solid var(--wr)"><b>${ti('user-plus')} Pendaftar menunggu ACC (${P.length})</b>
      <p class="ket mu" style="margin:2px 0 8px;font-size:13px">Siswa mendaftar dari Ekskul-Ku (maks. 3 ekskul per siswa).</p>
      ${table(['Nama', 'NIS', 'Kelas', 'Ekskul lain yang diikuti', 'Daftar', ''], P.map((p) => [`<b>${esc(p.student.name)}</b>`, esc(p.student.nis || ''), esc(p.student.classroom || '-'), p.other,
        fd(p.requested_at), `<div class="row" style="flex-wrap:nowrap;gap:6px"><button class="btn sm nf" type="button" data-acc="${p.member_id}">${ti('check')} ACC</button><button class="btn o sm nf" type="button" data-rej="${p.member_id}">Tolak</button></div>`]))}</div>` : '')
    + `<div class="card">
    ${M ? `<div class="row" style="margin-bottom:10px"><button class="btn nf" type="button" id="mAdd">${ti('user-plus')} Tambah anggota</button>${D.last_year_members && !D.members.length ? `<button class="btn o nf" type="button" id="mCopy">${ti('users-group')} Salin anggota tahun lalu</button>` : ''}</div>
      <p class="ket mu" style="margin:0 0 10px;font-size:13px">Pilih jabatan untuk menunjuk pengurus siswa (koordinator hanya satu). Centang <b>Boleh mencatat</b> agar pengurus bisa membuka pertemuan, mengisi jurnal & presensi; validasi tetap oleh guru. Predikat untuk rapor diisi di tab <b>Nilai Rapor</b>.</p>` : ''}
    ${table(['Nama', 'NIS', 'Kelas', 'Jabatan', ...(M ? ['Boleh mencatat', 'H', 'I', 'S', 'A', '% hadir', ''] : [])],
      D.members.map((m) => [`<b>${esc(m.student.name)}</b>`, esc(m.student.nis || ''), esc(m.student.classroom || '-'),
        M ? roleSel(m) : (m.role ? pill(ROLES[m.role], 'ok') : '<span class="mu">Anggota</span>'),
        ...(M ? [`<input type="checkbox" data-rec="${m.member_id}" ${m.can_record ? 'checked' : ''} ${m.role ? '' : 'disabled'} style="width:auto">`, m.H, m.I, m.S, m.A, pct(m.percent),
          `<button class="btn o sm nf" type="button" data-del="${m.member_id}" title="Keluarkan">${ti('trash')}</button>`] : [])]), 'Belum ada anggota.')}</div>`;
  if (!M) return;
  const put = (mid, body) => busy(null, async () => { const r = await api(`ekskul/${id}/members/${mid}`, { method: 'PUT', body }); toast(r.message); reload(); });
  $$('[data-role]', box).forEach((s) => (s.onchange = () => put(s.dataset.role, { role: s.value || null })));
  $$('[data-rec]', box).forEach((c) => (c.onchange = () => put(c.dataset.rec, { can_record: c.checked })));
  $$('[data-del]', box).forEach((b) => (b.onclick = () => { if (confirm('Keluarkan anggota ini? Riwayat presensinya tetap tersimpan.')) busy(b, async () => { const r = await api(`ekskul/${id}/members/${b.dataset.del}`, { method: 'DELETE' }); toast(r.message); reload(); }); }));
  $('#mAdd', box).onclick = () => addMembers(D, reload);
  $$('[data-acc]', box).forEach((b) => (b.onclick = () => busy(b, async () => { const r = await api(`ekskul/${id}/members/${b.dataset.acc}/approve`, { method: 'POST' }); toast(r.message); reload(); })));
  $$('[data-rej]', box).forEach((b) => (b.onclick = () => { const note = prompt('Alasan menolak (opsional, dikirim ke siswa):', ''); if (note === null) return;
    busy(b, async () => { const r = await api(`ekskul/${id}/members/${b.dataset.rej}/reject`, { method: 'POST', body: { note } }); toast(r.message); reload(); }); }));
  const cp = $('#mCopy', box); if (cp) cp.onclick = () => busy(cp, async () => { const r = await api(`ekskul/${id}/members/copy`, { method: 'POST' }); toast(r.message); reload(); });
}

// ── Nilai rapor: koordinator mengisi predikat (draf) lalu mengirim; langsung berlaku di rapor ──
const KATA = { A: 'sangat baik', B: 'baik', C: 'cukup baik', D: 'kurang baik' };
function gradesTab(box, D, reload) {
  const id = D.item.id, L = D.leger, ms = D.members;
  const changed = ms.filter((m) => (m.grade || null) !== (m.sent || null)), ready = changed.filter((m) => !m.grade || m.leger_column);
  const blank = ms.filter((m) => !m.grade).length;
  const state = (m) => !L.enabled ? '' : m.grade && !m.leger_column ? pill('Nama tidak ada di master', 'er') : m.sent && m.sent === m.grade ? pill('Di rapor', 'ok')
    : m.sent ? pill('Diubah, rapor masih ' + m.sent, 'wr') : m.grade ? pill('Belum dikirim', 'mu') : pill('Kosong', 'mu');
  const names = L.columns.length ? L.columns.map(esc).join(', ') : '';
  box.innerHTML = `<div class="card"><div class="row" style="align-items:center"><div class="grow"><b>Nilai rapor anggota · ${esc(D.semester)} ${esc(D.year)}</b>
      <p class="ket mu" style="margin:2px 0 0;font-size:13px">${L.enabled ? 'Begitu dikirim, nilai langsung tampil di rapor siswa dari semua kelas, tanpa menunggu wali kelas.' : 'Paket sekolah belum memuat Leger Rapor. Predikat tersimpan dan ikut di ekspor Excel.'}</p></div>
      ${L.enabled ? `<button class="btn nf" type="button" id="gSend" ${ready.length && !L.lock ? '' : 'disabled'}>${ready.length ? (L.sent_at ? 'Kirim ulang' : 'Kirim ke rapor') + ` (${ready.length})` : L.sent_at ? 'Semua sudah terkirim' : 'Kirim ke rapor'}</button>` : ''}</div>
    ${L.enabled && L.lock ? `<div class="alert wr" style="margin-top:10px">${esc(L.lock)}</div>` : ''}
    ${L.enabled ? `<div class="row" style="align-items:end;margin-top:10px"><div style="max-width:320px"><label for="gName">Nama di rapor (dari master leger)</label><select id="gName"><option value="">${!L.name && names ? 'Otomatis: ' + names : 'Cocokkan otomatis'}</option>${L.names.map((n) => `<option ${n === L.name ? 'selected' : ''}>${esc(n)}</option>`).join('')}</select></div></div>
      ${L.missing_grades.length ? `<div class="alert er" style="margin-top:10px">${esc(D.item.name)} tidak ditemukan di master leger tingkat ${L.missing_grades.map((g) => esc(g || '(tanpa tingkat)')).join(', ')}. Pilih namanya di atas agar nilai bisa dikirim.</div>` : ''}` : ''}
    ${blank && ms.length ? `<p class="mu" style="margin:10px 0 0">${blank} anggota belum dinilai. ${esc(D.item.name)} tidak tampil di rapor mereka.</p>` : ''}
    <div class="krt krt-g" style="margin-top:12px">${table(['Nama', 'Kelas', 'Hadir', 'Predikat', 'Kalimat di rapor', L.enabled ? 'Status' : ''], ms.map((m) => [`<b>${esc(m.student.name)}</b>`, esc(m.student.classroom || '-'), pct(m.percent),
      `<select data-grade="${m.member_id}" style="width:86px" aria-label="Predikat ${esc(m.student.name)}"><option value="">Pilih</option>${Object.keys(KATA).map((g) => `<option ${m.grade === g ? 'selected' : ''}>${g}</option>`).join('')}</select>`,
      m.grade ? `Melaksanakan ${esc(m.leger_column || D.item.name)} dengan ${KATA[m.grade]}` : '<span class="mu">Belum dinilai</span>', state(m)]), 'Belum ada anggota.')}</div>
    ${L.sent_at ? `<p class="mu" style="margin:10px 0 0;font-size:13px">Terakhir dikirim ${new Date(L.sent_at).toLocaleString('id-ID', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' })}.${L.deadline ? ' Kiriman dikunci setelah tenggat cetak rapor, ' + fd(L.deadline) + '.' : ''}</p>` : ''}</div>`;
  $$('[data-grade]', box).forEach((s) => (s.onchange = () => busy(s, async () => { await api(`ekskul/${id}/members/${s.dataset.grade}`, { method: 'PUT', body: { grade: s.value || null } }); await reload(); })));
  const b = $('#gSend', box); if (b) b.onclick = () => busy(b, async () => { const r = await api(`ekskul/${id}/leger`, { method: 'POST' }); toast(r.message); await reload(); });
  const n = $('#gName', box); if (n) n.onchange = () => busy(n, async () => { const r = await api(`ekskul/${id}/leger`, { method: 'PUT', body: { name: n.value || null } }); toast(r.message); await reload(); });
}

function addMembers(D, reload) {
  const id = D.item.id;
  const d = dialog('Tambah anggota ' + D.item.name, `<div class="row"><div><label>Kelas</label><select id="aK"><option value="">— pilih kelas —</option>${D.classrooms.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join('')}</select></div>
      <div><label>atau cari nama / NIS</label><input id="aQ" placeholder="Ketik min. 2 huruf"></div></div>
    <div id="aL" style="max-height:300px;overflow:auto;margin:10px 0"><p class="mu">Pilih kelas atau cari siswa.</p></div>
    <details><summary class="linkbtn" style="font-size:13px">Tempel daftar NIS</summary><textarea id="aN" rows="3" placeholder="Satu NIS per baris atau dipisah koma" style="margin-top:6px"></textarea></details>
    <button class="btn" id="aS" type="button" style="margin-top:12px">${ti('user-plus')} Tambahkan</button>`);
  d.classList.add('wide');
  const list = $('#aL', d);
  const load = async (qs) => {
    const rows = await api(`ekskul/${id}/candidates?` + qs);
    list.innerHTML = rows.length ? `<label style="display:flex;gap:8px;align-items:center;font-weight:600"><input type="checkbox" id="aAll" style="width:auto"> Pilih semua (${rows.length})</label>`
      + rows.map((s) => `<label style="display:flex;gap:8px;align-items:center;padding:4px 0"><input type="checkbox" value="${s.id}" data-c style="width:auto"> ${esc(s.name)} <span class="mu">${esc(s.nis || '')} · ${esc(s.classroom || '-')}</span></label>`).join('')
      : '<p class="mu">Tidak ada siswa (atau semua sudah jadi anggota).</p>';
    const all = $('#aAll', d); if (all) all.onchange = () => $$('[data-c]', d).forEach((c) => (c.checked = all.checked));
  };
  $('#aK', d).onchange = (e) => e.target.value && load('classroom_id=' + e.target.value).catch((x) => toast(x.message, true));
  let t; $('#aQ', d).oninput = (e) => { clearTimeout(t); const v = e.target.value.trim(); if (v.length >= 2) t = setTimeout(() => load('q=' + encodeURIComponent(v)).catch((x) => toast(x.message, true)), 300); };
  $('#aS', d).onclick = (e) => busy(e.target, async () => {
    const ids = $$('[data-c]:checked', d).map((c) => +c.value), nis = $('#aN', d).value.trim();
    if (!ids.length && !nis) throw new Error('Pilih siswa atau tempel NIS dulu.');
    const r = await api(`ekskul/${id}/members`, { method: 'POST', body: { student_ids: ids, nis } }); toast(r.message); d.close(); reload();
  });
}

function sessionsTab(box, D, reload) {
  const today = D.sessions.find((s) => s.date === D.today);
  box.innerHTML = `<div class="card">
    ${D.can_record ? `<div class="row" style="align-items:end;margin-bottom:12px">
      ${today ? `<a class="btn nf" href="#/ekskul?sesi=${today.id}">${ti('notebook')} Buka pertemuan hari ini (ke-${today.number})</a>`
        : `<button class="btn nf" type="button" id="sOpen">${ti('check')} Mulai pertemuan hari ini</button>`}
      ${D.can_manage ? `<div style="flex:0 1 180px"><label for="sDate">Isi pertemuan tanggal lain</label><input type="date" id="sDate" max="${D.today}"></div><button class="btn o nf" type="button" id="sBack">Buat</button>` : ''}</div>
      <p class="ket mu" style="margin:0 0 10px;font-size:13px">Selama pertemuan <b>dibuka</b>, anggota scan QR ekskul dari HP-nya. Pada jam jadwal, scan pertama membuka pertemuan otomatis.</p>` : ''}
    ${table(['Tanggal', 'Ke-', 'Semester', 'Materi / topik', 'Hadir', 'Status', ''], D.sessions.map((s) => [fd(s.date), s.number, esc(s.semester), s.topic ? esc(s.topic) : '<span class="mu">Jurnal belum diisi</span>',
      `${s.hadir}/${D.members.length}`, sessPill(s), `<a class="btn o sm nf" href="#/ekskul?sesi=${s.id}">${D.can_record ? 'Kelola' : 'Lihat'}</a>`]), 'Belum ada pertemuan tahun ajaran ini.')}</div>`;
  const open = (date) => busy(null, async () => { const r = await api(`ekskul/${D.item.id}/sessions`, { method: 'POST', body: date ? { date } : {} }); toast(r.message); go('ekskul', { sesi: r.session.id }); });
  const o = $('#sOpen', box); if (o) o.onclick = () => open();
  const b = $('#sBack', box); if (b) b.onclick = () => { const v = $('#sDate', box).value; if (!v) return toast('Pilih tanggal dulu.', true); open(v); };
}

function recapTab(box, D) {
  box.innerHTML = `<div class="card"><div class="row" style="justify-content:space-between;align-items:center;margin-bottom:8px"><b>Rekap kehadiran ${esc(D.year)}</b>
    <a class="btn o sm nf" href="/api/ekskul/${D.item.id}/export">${ti('download')} Ekspor Excel</a></div>
    <p class="ket mu" style="margin:0 0 10px;font-size:13px">Excel berisi sheet Jurnal Kegiatan, Kehadiran, Rekap Kehadiran, dan Evaluasi — sama dengan template sekolah.</p>
    ${table(['Nama', 'Kelas', 'Jabatan', 'Hadir', 'Izin', 'Sakit', 'Alpa', 'Total', '% hadir'], D.members.map((m) => [esc(m.student.name), esc(m.student.classroom || '-'), m.role ? esc(ROLES[m.role]) : '-',
      m.H, m.I, m.S, m.A, m.total, m.percent === null ? '-' : `<b style="color:var(--${m.percent >= 75 ? 'ok' : m.percent >= 50 ? 'wr' : 'er'})">${pct(m.percent)}</b>`]), 'Belum ada anggota.')}</div>`;
}

function evalTab(box, D, reload) {
  const v = D.evaluation || {};
  const F = [['target', 'Target kegiatan'], ['achievement', 'Capaian kegiatan'], ['participation', 'Partisipasi siswa'], ['accomplishment', 'Prestasi / produk'], ['obstacle', 'Kendala umum'], ['recommendation', 'Rekomendasi / tindak lanjut']];
  const n = D.sessions.filter((s) => s.semester === D.semester).length;
  box.innerHTML = `<form class="card" id="evf"><b>Evaluasi semester ${esc(D.semester)} ${esc(D.year)}</b><p class="mu" style="margin:4px 0 8px">${n} pertemuan tercatat di semester ini.${v.updated_at ? ' Terakhir disimpan ' + fd(v.updated_at) + '.' : ''}</p>
    ${F.map(([k, l]) => `<label>${l}</label><textarea name="${k}" rows="2" maxlength="3000">${esc(v[k] || '')}</textarea>`).join('')}
    <button class="btn" style="margin-top:12px">${ti('check')} Simpan evaluasi</button></form>`;
  $('#evf', box).onsubmit = (e) => { e.preventDefault(); busy(e.submitter, async () => { const r = await api(`ekskul/${D.item.id}/evaluation`, { method: 'PUT', body: Object.fromEntries(new FormData(e.target)) }); toast(r.message); reload(); }); };
}

function qrTab(box, D, reload) {
  const id = D.item.id;
  box.innerHTML = `<div class="card"><div class="pf" style="align-items:center;gap:16px;flex-wrap:wrap">
    <img src="/api/ekskul/${id}/qr.svg?t=${Date.now()}" alt="QR presensi ${esc(D.item.name)}" width="190" height="190" style="border-radius:12px;background:#fff">
    <div style="flex:1;min-width:220px"><b>QR presensi ${esc(D.item.name)} (statis)</b>
      <p class="ket mu" style="margin:4px 0 8px">Cetak & laminasi, bawa/tempel di lokasi kegiatan. Anggota membuka <b>Ekskul-Ku → Scan QR ekskul</b>. Scan diterima hanya dari akun anggota dengan HP terdaftar, saat pertemuan dibuka atau pada jam jadwal${D.item.require_wifi ? ', dan dari WiFi sekolah' : ''}.</p>
      <code class="code">${esc(D.qr.payload)}</code>
      <div class="row" style="margin-top:10px"><a class="btn nf" href="/ekskul/cetak-qr?id=${id}&print=1" target="_blank" rel="noopener" data-printlink>${ti('printer')} Cetak QR</a>
        <button class="btn o nf" type="button" id="qRot">${ti('refresh')} Perbarui QR</button></div>
      <p class="ket mu" style="margin:8px 0 0;font-size:12px">Perbarui bila QR bocor/difoto ke luar. QR lama langsung tidak berlaku — cetak ulang setelahnya.</p></div></div></div>`;
  $('#qRot', box).onclick = (e) => { if (confirm('Perbarui QR? QR yang sudah dicetak tidak berlaku lagi.')) busy(e.target, async () => { const r = await api(`ekskul/${id}/qr/rotate`, { method: 'POST' }); toast(r.message); reload(); }); };
}

// ── Satu pertemuan: presensi + jurnal ─────────────────────────────
async function sessionPage(el, sid) {
  const D = await api('ekskul/sessions/' + sid);
  const s = D.session, R = D.can_record && s.status !== 'tervalidasi', M = D.can_manage;
  const count = (k) => D.rows.filter((r) => r.status === k).length;
  el.innerHTML = hdr(`${D.ekskul.name} · pertemuan ke-${s.number}`, `${fd(s.date)} · semester ${esc(s.semester)} · ${sessPill(s)}`,
    `<a class="btn o nf" href="#/ekskul?id=${D.ekskul.id}&tab=pertemuan">${ti('arrow-left')} Kembali</a>`)
    + (s.status === 'dibuka' && D.can_record ? `<div class="alert ok">${ti('qrcode')} Pertemuan dibuka — anggota bisa scan QR ekskul sekarang. Tekan <b>Muat ulang</b> untuk melihat yang sudah scan.</div>` : '')
    + (s.status === 'tervalidasi' ? `<div class="alert ok">Tervalidasi guru${s.validated_at ? ' · ' + fd(s.validated_at) : ''}. Data terkunci.</div>` : '')
    + `<div class="card"><div class="row" style="justify-content:space-between;align-items:center"><b>Presensi anggota</b>
        <span class="mu">Hadir ${count('H')} · Izin ${count('I')} · Sakit ${count('S')} · Alpa ${count('A')} · Belum ${count(null)}</span></div>
      ${R ? `<div class="row" style="margin:8px 0"><button class="btn o sm nf" type="button" id="pAll">Tandai belum presensi = Hadir</button><button class="btn o sm nf" type="button" id="pRe">${ti('refresh')} Muat ulang</button></div>` : ''}
      ${table(['Nama', 'Kelas', 'Status', 'Check-in', 'Catatan'], D.rows.map((r) => [`<b>${esc(r.student.name)}</b>`, esc(r.student.classroom || '-'),
        R ? `<div class="ek-seg" data-sid="${r.student.id}">${Object.entries(ST).map(([k, [l, c]]) => `<button type="button" data-v="${k}" class="${r.status === k ? 'on ' + c : ''}" title="${l}">${k}</button>`).join('')}</div>`
          : (r.status ? pill(ST[r.status][0], ST[r.status][1]) : '<span class="pl mu">Belum</span>'),
        r.time ? esc(r.time) + (r.method === 'qr' ? ' <span class="mu">QR</span>' : '') : '-',
        R ? `<input data-note="${r.student.id}" value="${esc(r.note || '')}" maxlength="190" placeholder="opsional" style="min-width:120px">` : esc(r.note || '')]), 'Belum ada anggota.')}
      ${R ? `<button class="btn" type="button" id="pSave" style="margin-top:10px">${ti('check')} Simpan presensi</button>` : ''}</div>
    <form class="card" id="jf"><b>Jurnal kegiatan</b>
      <div class="row"><div><label>Jam mulai</label><input type="time" name="starts_at" value="${esc(s.starts_at || '')}"></div><div><label>Jam selesai</label><input type="time" name="ends_at" value="${esc(s.ends_at || '')}"></div><div><label>Tempat</label><input name="place" value="${esc(s.place || '')}" maxlength="120"></div></div>
      <label>Materi / topik</label><input name="topic" value="${esc(s.topic || '')}" maxlength="190" required>
      <label>Tujuan kegiatan</label><textarea name="objective" rows="2">${esc(s.objective || '')}</textarea>
      <label>Metode</label><input name="method" value="${esc(s.method || '')}" maxlength="190" placeholder="Mis. praktik, diskusi, latihan">
      <label>Uraian aktivitas</label><textarea name="activity" rows="3">${esc(s.activity || '')}</textarea>
      <label>Hasil / capaian</label><textarea name="result" rows="2">${esc(s.result || '')}</textarea>
      <div class="row"><div><label>Kendala</label><textarea name="obstacle" rows="2">${esc(s.obstacle || '')}</textarea></div><div><label>Tindak lanjut</label><textarea name="follow_up" rows="2">${esc(s.follow_up || '')}</textarea></div></div>
      <label>Dokumentasi (foto)</label>${D.session.photo_url ? `<p style="margin:4px 0"><a href="${esc(D.session.photo_url)}" target="_blank" rel="noopener"><img src="${esc(D.session.photo_url)}" alt="Dokumentasi" style="max-width:220px;border-radius:10px"></a></p>` : ''}
      ${R ? `<input type="file" name="photo" accept="image/*">` : ''}
      ${R ? `<button class="btn" style="margin-top:12px">${ti('check')} Simpan jurnal</button>` : ''}</form>
    <div class="row">
      ${R && s.status === 'dibuka' ? `<button class="btn o nf" type="button" id="sClose">${ti('lock')} Tutup pertemuan</button>` : ''}
      ${M && s.status === 'selesai' ? `<button class="btn o nf" type="button" id="sReopen">${ti('refresh')} Buka lagi</button>` : ''}
      ${M && s.status !== 'tervalidasi' ? `<button class="btn nf" type="button" id="sVal">${ti('circle-check')} Validasi</button>` : ''}
      ${M && s.status === 'tervalidasi' ? `<button class="btn o nf" type="button" id="sUnval">Batalkan validasi</button>` : ''}
      ${M && s.status !== 'tervalidasi' ? `<button class="btn o er nf" type="button" id="sDel">${ti('trash')} Hapus pertemuan</button>` : ''}</div>`;
  if (!R) $$('#jf input, #jf textarea', el).forEach((i) => (i.disabled = true));
  const reload = () => sessionPage(el, sid);
  $$('.ek-seg', el).forEach((g) => g.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-v]'); if (!b) return;
    $$('button', g).forEach((x) => (x.className = '')); b.className = 'on ' + ST[b.dataset.v][1];
  }));
  const rows = () => $$('.ek-seg', el).map((g) => { const on = $('button.on', g); return on ? { student_id: +g.dataset.sid, status: on.dataset.v, note: $(`[data-note="${g.dataset.sid}"]`, el)?.value || null } : null; }).filter(Boolean);
  const act = (id, fn) => { const b = $('#' + id, el); if (b) b.onclick = () => busy(b, fn); };
  act('pAll', async () => $$('.ek-seg', el).forEach((g) => { if (!$('button.on', g)) $('button[data-v="H"]', g).className = 'on ok'; }));
  act('pRe', async () => reload());
  act('pSave', async () => { const r = await api(`ekskul/sessions/${sid}/attendance`, { method: 'PUT', body: { rows: rows() } }); toast(r.message); reload(); });
  const jf = $('#jf', el);
  if (R) jf.onsubmit = (e) => { e.preventDefault(); busy(e.submitter, async () => { const f = new FormData(jf); if (!f.get('photo')?.size) f.delete('photo'); const r = await api(`ekskul/sessions/${sid}/journal`, { method: 'POST', form: f }); toast(r.message); reload(); }); };
  act('sClose', async () => { if (!confirm('Tutup pertemuan? Anggota yang belum presensi dicatat Alpa dan scan QR ditutup.')) return; if (rows().length) await api(`ekskul/sessions/${sid}/attendance`, { method: 'PUT', body: { rows: rows() } }); const r = await api(`ekskul/sessions/${sid}/close`, { method: 'POST' }); toast(r.message); reload(); });
  act('sReopen', async () => { const r = await api(`ekskul/sessions/${sid}/reopen`, { method: 'POST' }); toast(r.message); reload(); });
  act('sVal', async () => { if (!confirm('Validasi pertemuan ini? Jurnal & presensi akan dikunci. Anggota yang belum presensi dicatat Alpa.')) return; const r = await api(`ekskul/sessions/${sid}/validate`, { method: 'POST' }); toast(r.message); reload(); });
  act('sUnval', async () => { const r = await api(`ekskul/sessions/${sid}/validate`, { method: 'DELETE' }); toast(r.message); reload(); });
  act('sDel', async () => { if (!confirm('Hapus pertemuan ini beserta presensinya?')) return; const r = await api(`ekskul/sessions/${sid}`, { method: 'DELETE' }); toast(r.message); go('ekskul', { id: D.ekskul.id, tab: 'pertemuan' }); });
}

function catalogCard(C) {
  const left = C.max - C.used;
  const btn = (x) => x.my_status === 'aktif' ? pill('Anggota', 'ok')
    : x.my_status === 'menunggu' ? `${pill('Menunggu ACC', 'wr')} <button class="btn o sm nf" type="button" data-unreg="${x.id}">Batal</button>`
      : x.full ? pill('Kuota penuh', 'er') : !x.teacher ? pill('Belum ada pembina', 'mu')
        : left <= 0 ? pill(x.my_status === 'ditolak' ? 'Ditolak' : 'Batas ' + C.max + ' ekskul', 'mu')
          : `${x.my_status === 'ditolak' ? pill('Ditolak', 'er') + ' ' : ''}<button class="btn sm nf" type="button" data-reg="${x.id}">${ti('plus')} ${x.my_status === 'ditolak' ? 'Daftar lagi' : 'Daftar'}</button>`;
  return `<div class="card"><div class="row" style="justify-content:space-between;align-items:center"><b style="font-size:16px">${ti('users-group')} Pilih ekskul</b>
      <span class="pl ${left > 0 ? 'ok' : 'mu'}">${C.used}/${C.max} dipilih</span></div>
    <p class="ket mu" style="margin:4px 0 10px">Pilih maksimal ${C.max} ekskul (termasuk yang menunggu ACC). Guru pembina akan meng-ACC pendaftaranmu.</p>
    ${C.items.length ? table(['Ekskul', 'Jadwal', 'Pembina', 'Anggota', ''], C.items.map((x) => [`<b>${esc(x.name)}</b><div class="mu" style="font-size:12px">${esc(x.category || '')}</div>`
      + (x.my_status === 'ditolak' && x.my_note ? `<div class="mu" style="font-size:12px">Catatan pembina: ${esc(x.my_note)}</div>` : ''),
      esc(x.schedule) + (x.location ? `<div class="mu" style="font-size:12px">${esc(x.location)}</div>` : ''), esc(x.teacher?.name || '-'), x.members + (x.quota ? '/' + x.quota : ''), btn(x)]))
      : empty('Belum ada ekskul yang dibuka admin.')}</div>`;
}

// ── Siswa: Ekskul-Ku + scan QR ────────────────────────────────────
async function studentHome(el) {
  const [D, C] = await Promise.all([api('ekskul-mine'), api('ekskul-catalog')]);
  const online = navigator.onLine && !S.offline;
  const anyOpen = D.items.some((x) => x.today.scan_open && x.today.status !== 'H');
  el.innerHTML = hdr('Ekskul-Ku', `Tahun ajaran ${esc(D.year)} · semester ${esc(D.semester)}`)
    + `<div class="card"><b>${ti('qrcode')} Presensi ekskul</b>
      ${anyOpen ? '<p style="margin:4px 0 10px"><b style="color:var(--ok)">Ada pertemuan yang sedang dibuka.</b></p>' : ''}<p class="ket mu" style="margin:4px 0 10px">Scan QR ekskul yang dibawa pembina/pengurus saat kegiatan.${anyOpen ? '' : ' Scan diterima saat pertemuan dibuka atau pada jam jadwal ekskul.'}</p>
      <div id="eCam"></div>
      <div class="row"><button class="btn" id="eScan" type="button" ${online && D.items.length ? '' : 'disabled'}>${ti('camera')} Scan QR ekskul</button></div>
      <details style="margin-top:12px"><summary class="linkbtn" style="font-size:13px">Kamera bermasalah? Ketik kode di bawah QR</summary>
        <form class="row" id="eForm" style="margin-top:8px"><div><label for="eCode">Kode QR ekskul</label><input id="eCode" autocapitalize="characters" autocomplete="off" placeholder="MPE-…" maxlength="40" required></div><button class="btn nf" ${online ? '' : 'disabled'}>Kirim</button></form></details></div>
    ${D.items.length ? D.items.map((x) => `<div class="card"><div class="row" style="justify-content:space-between;align-items:center"><div><b style="font-size:16px">${esc(x.name)}</b>${x.role ? ' ' + pill(ROLES[x.role], 'ok') : ''}
        <div class="mu">${esc(x.schedule)}${x.location ? ' · ' + esc(x.location) : ''} · Pembina: ${esc(x.teacher?.name || '-')}</div></div>
        <div>${x.today.status ? pill('Hari ini: ' + ST[x.today.status][0], ST[x.today.status][1]) : x.today.scan_open ? pill('Bisa scan sekarang', 'ok') : ''}</div></div>
      <div class="gr kas-mini" style="margin-top:8px"><div><span class="mu">Hadir</span><b>${x.recap.H ?? 0}</b></div><div><span class="mu">Izin/Sakit</span><b>${(x.recap.I ?? 0) + (x.recap.S ?? 0)}</b></div>
        <div><span class="mu">Alpa</span><b>${x.recap.A ?? 0}</b></div><div><span class="mu">% hadir</span><b>${pct(x.recap.percent)}</b></div></div>
      <div class="row" style="margin-top:8px"><a class="btn o sm nf" href="#/ekskul?id=${x.id}">${x.can_record ? ti('notebook') + ' Kelola pertemuan' : 'Lihat anggota & pertemuan'}</a></div></div>`).join('')
      : `<div class="card">${empty('Kamu belum menjadi anggota ekskul.', '<p class="mu">Pilih ekskul di bawah. Setelah di-ACC guru pembina, ekskul muncul di sini.</p>')}</div>`}
    ${catalogCard(C)}`;
  $$('[data-reg]', el).forEach((b) => (b.onclick = () => busy(b, async () => { const r = await api(`ekskul/${b.dataset.reg}/register`, { method: 'POST' }); toast(r.message); render(); })));
  $$('[data-unreg]', el).forEach((b) => (b.onclick = () => { if (confirm('Batalkan pendaftaran ini?')) busy(b, async () => { const r = await api(`ekskul/${b.dataset.unreg}/register`, { method: 'DELETE' }); toast(r.message); render(); }); }));
  const send = async (code) => {
    window.MP.camera.stopCamera();
    try { const r = await api('ekskul-scan', { method: 'POST', body: { code: code.trim() } }); toast(r.message); navigator.vibrate?.(120); render(); }
    catch (x) { toast(x.message, true); $('#eScan', el).disabled = false; }
  };
  $('#eForm', el).onsubmit = (e) => { e.preventDefault(); send($('#eCode', el).value); };
  $('#eScan', el).onclick = async (e) => {
    e.target.disabled = true;
    try { await window.MP.camera.startCamera($('#eCam', el), send, { pattern: /^MPE-\d+-/i, hint: 'Arahkan kamera ke QR ekskul.' }); }
    catch (x) { toast(x.message, true); e.target.disabled = false; }
  };
}
