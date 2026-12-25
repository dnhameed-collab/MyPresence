@extends('legal.layout', ['key' => 'privacy'])
@section('doc')
@php $c = config('legal.company'); $r = config('legal.retention'); $keep = (int) config('tenancy.backup_keep'); $alumni = (int) config('tenancy.alumni_retention_days'); $audit = (int) config('tenancy.audit_keep_days'); @endphp
<p>Kebijakan ini menjelaskan data pribadi apa yang diproses MyPresence, untuk apa, siapa yang bertanggung jawab, dan apa hak Anda. Kebijakan ini berlaku untuk situs parama.sbs, semua subdomain sekolah (*.parama.sbs), aplikasi web (PWA), dan aplikasi Android MyPresence.</p>

<h2>1. Penyelenggara dan peran</h2>
<p><b>{{ $c['name'] }}</b> diselenggarakan oleh {{ $c['owner'] }}, {{ $c['form'] }} dengan NIB {{ $c['nib'] }} (KBLI {{ $c['kbli'] }}), beralamat di {{ $c['address'] }}. MyPresence terdaftar sebagai Penyelenggara Sistem Elektronik Lingkup Privat di Kementerian Komunikasi dan Digital dengan nomor {{ $c['pse'] }}.</p>
<table><tr><th>Data</th><th>Pengendali</th><th>Peran MyPresence</th></tr>
<tr><td class="wrap">Data guru, siswa, orang tua/wali, presensi, nilai, rapor, dan isi lain yang dimasukkan sekolah</td><td class="wrap">Sekolah</td><td class="wrap">Prosesor, hanya atas perintah sekolah berdasarkan <a href="{{ route('legal.show', 'perjanjian-pemrosesan-data') }}">Perjanjian Pemrosesan Data</a></td></tr>
<tr><td class="wrap">Data akun admin sekolah untuk pendaftaran, tagihan, dan dukungan</td><td class="wrap">MyPresence</td><td class="wrap">Pengendali</td></tr>
<tr><td class="wrap">Data teknis pengunjung parama.sbs (log, keamanan)</td><td class="wrap">MyPresence</td><td class="wrap">Pengendali</td></tr></table>
<p>Untuk data siswa dan guru, sekolah Anda adalah pihak pertama yang bertanggung jawab. Ajukan permintaan tentang data tersebut ke sekolah; MyPresence membantu sekolah memenuhinya.</p>

<h2>2. Data yang diproses</h2>
<ul>
<li><b>Siswa:</b> nama, NIS, NISN, kelas/rombel, jenis kelamin, tempat dan tanggal lahir, alamat, foto profil (opsional), dan isian biodata rapor yang diisi sekolah.</li>
<li><b>Orang tua/wali:</b> nama, alamat, nomor telepon, dan isian biodata rapor lain yang diisi sekolah.</li>
<li><b>Guru dan pegawai:</b> nama, NIK/NIP/NUPTK bila diisi, jabatan, tugas mengajar, wali kelas, foto profil, email dan nomor HP (opsional).</li>
<li><b>Kegiatan belajar:</b> presensi harian dan per jam pelajaran beserta jam scan dan keterlambatan, izin/sakit, jurnal mengajar, tugas dan berkas jawaban, jawaban dan nilai CBT, daftar nilai, leger, rapor, ekstrakurikuler, pembiasaan, kas kelas.</li>
<li><b>Akun dan keamanan:</b> nama pengguna, kata sandi (disimpan sebagai hash), kunci publik passkey, perangkat terdaftar, langganan notifikasi, alamat IP (termasuk saat scan, untuk aturan jaringan WiFi sekolah bila diaktifkan), log masuk, dan log aktivitas.</li>
<li><b>Admin dan tagihan:</b> nama, email, nomor HP admin, data sekolah, faktur, dan bukti pembayaran.</li>
</ul>
<p><b>Yang tidak kami kumpulkan:</b> lokasi GPS, foto selfie untuk presensi, iklan, atau pelacak pihak ketiga. Login sidik jari/Face ID memakai passkey: data biometrik tetap di perangkat Anda dan tidak pernah dikirim ke server.</p>

<h2>3. Data anak</h2>
<p>Sebagian besar siswa berusia di bawah 18 tahun. Data anak hanya diproses atas perintah sekolah untuk penyelenggaraan pendidikan. Sekolah, sebagai pengendali, memberi tahu orang tua/wali dan memperoleh persetujuan orang tua/wali bila diperlukan; MyPresence menyediakan pencatatan bukti persetujuan per siswa di menu Data &amp; Privasi. Orang tua/wali mengajukan hak atas data anaknya melalui sekolah.</p>

<h2>4. Tujuan dan dasar pemrosesan</h2>
<table><tr><th>Tujuan</th><th>Dasar (Pasal 20 UU 27/2022)</th></tr>
<tr><td class="wrap">Presensi, jadwal KBM, jurnal, penugasan, CBT, nilai, leger, rapor, informasi sekolah, ekstrakurikuler</td><td class="wrap">Tugas pendidikan sekolah dan perjanjian layanan sekolah dengan MyPresence</td></tr>
<tr><td class="wrap">Akun, login, pembatasan perangkat, pencegahan kecurangan presensi</td><td class="wrap">Perjanjian layanan dan kepentingan sah untuk keamanan</td></tr>
<tr><td class="wrap">Notifikasi ke HP</td><td class="wrap">Persetujuan pengguna, bisa dicabut di pengaturan perangkat</td></tr>
<tr><td class="wrap">Tagihan langganan dan dukungan teknis</td><td class="wrap">Perjanjian dengan sekolah</td></tr>
<tr><td class="wrap">Backup, log, dan audit keamanan</td><td class="wrap">Kewajiban hukum sebagai PSE dan kepentingan sah</td></tr></table>
<p>Data tidak dijual, tidak dipakai untuk iklan atau profil pemasaran, dan tidak dipakai untuk melatih model kecerdasan buatan. Tim MyPresence membuka data sekolah hanya untuk dukungan yang diminta, perbaikan gangguan, atau insiden; setiap akses tercatat dan terlihat oleh admin sekolah di Log Akses.</p>

<h2>5. Pihak lain dan transfer ke luar negeri</h2>
<table><tr><th>Pihak</th><th>Keperluan</th><th>Lokasi</th></tr>
@foreach (config('legal.subprocessors') as $p)<tr><td class="wrap">{{ $p['name'] }}</td><td class="wrap">{{ $p['purpose'] }}</td><td class="wrap">{{ $p['location'] }}</td></tr>@endforeach</table>
<p>Penyimpanan utama tetap di Indonesia. Bagian yang melintas ke luar negeri hanya lalu lintas jaringan Cloudflare dan sinyal notifikasi di atas, dengan penyedia yang memberi pelindungan setara melalui ketentuan kontraknya (Pasal 56 UU 27/2022). Data satu sekolah tidak dapat dilihat sekolah lain. Data hanya diserahkan ke aparat atas permintaan tertulis yang sah, dan sekolah diberi tahu kecuali hukum melarangnya.</p>

<h2>6. Masa simpan</h2>
<table><tr><th>Data</th><th>Disimpan sampai</th></tr>
<tr><td class="wrap">Data sekolah (guru, siswa, nilai, presensi, rapor)</td><td class="wrap">Selama sekolah berlangganan, atau sampai dihapus sekolah</td></tr>
<tr><td class="wrap">Setelah langganan berakhir</td><td class="wrap">{{ $r['export_days_after_end'] }} hari agar sekolah sempat mengekspor, lalu dihapus permanen secara otomatis (admin diperingatkan paling lambat 7 hari sebelumnya)</td></tr>
<tr><td class="wrap">Backup harian (terenkripsi)</td><td class="wrap">Dirotasi, paling lama {{ $keep }} hari setelah data dihapus</td></tr>
<tr><td class="wrap">Data siswa lulus/mutasi/keluar</td><td class="wrap">Dianonimkan setelah {{ $alumni }} hari (dapat diatur sekolah, minimal 180 hari); rekap kehadiran tanpa identitas tetap untuk statistik</td></tr>
<tr><td class="wrap">Berkas impor Excel dan daftar password awal</td><td class="wrap">{{ $r['import_days'] }} hari</td></tr>
<tr><td class="wrap">Log aplikasi / log aktivitas</td><td class="wrap">{{ $r['app_log_days'] }} hari / {{ $audit }} hari</td></tr>
<tr><td class="wrap">Faktur dan bukti pembayaran</td><td class="wrap">{{ $r['invoice_years'] }} tahun (kewajiban pembukuan dan pajak)</td></tr></table>

<h2>7. Keamanan dan kegagalan pelindungan data</h2>
<ul>
<li>Semua koneksi HTTPS; aplikasi Android hanya membuka *.parama.sbs lewat HTTPS.</li>
<li>Kata sandi di-hash; akun super-admin wajib verifikasi dua langkah; admin sekolah dapat memakai verifikasi dua langkah atau passkey{{ config('tenancy.school_admin_2fa') ? ' (diwajibkan)' : '' }}; perangkat per akun dan percobaan login dibatasi.</li>
<li>Data tiap sekolah dipisahkan dan diuji otomatis; unggahan diperiksa; halaman memakai Content Security Policy.</li>
<li>Backup harian dienkripsi (AES-256) dan disimpan di server hosting di Indonesia{{ config('tenancy.backup_offsite_disk') ? ', dengan salinan di penyimpanan terpisah (lihat bagian 5)' : '' }}; akses tim MyPresence tercatat.</li>
</ul>
<p>Bila terjadi kegagalan pelindungan data, MyPresence memberi tahu sekolah terdampak paling lambat 24 jam setelah dipastikan, memuat data yang terdampak, waktu dan cara kejadian, serta langkah pemulihan. Ini agar sekolah dapat memberi tahu subjek data dan lembaga dalam 3×24 jam (Pasal 46 UU 27/2022). Untuk data yang kami kendalikan sendiri, kami memberi tahu pengguna dan lembaga dalam 3×24 jam.</p>

<h2>8. Hak Anda</h2>
<p>Sesuai Pasal 5–13 UU 27/2022, Anda berhak mendapat informasi, melihat dan mendapat salinan data, memperbaiki data, meminta penghapusan atau penghentian pemrosesan, menarik persetujuan, meminta penundaan atau pembatasan, mendapat data dalam format yang bisa dipindahkan, serta menggugat ganti rugi. Beberapa hak dibatasi hukum; misalnya nilai dan rapor yang wajib diarsipkan sekolah.</p>
<ol>
<li>Siswa, orang tua/wali, dan guru mengajukan ke sekolah. Banyak data bisa dilihat dan diperbaiki di menu Profil.</li>
<li>Bila sekolah tidak merespons, atau menyangkut data yang kami kendalikan, hubungi Pejabat PDP kami (kontak di bawah).</li>
<li>Kami dapat meminta bukti identitas. Untuk anak, permintaan diajukan oleh atau bersama orang tua/wali.</li>
</ol>
<p>Permintaan dikonfirmasi dan diproses paling lambat 3×24 jam. Bila tidak puas, Anda dapat mengadu ke lembaga pelindungan data pribadi atau Kementerian Komunikasi dan Digital.</p>

<h2>9. Perubahan dan kontak</h2>
<p>Perubahan penting diumumkan di aplikasi dan diberitahukan ke admin sekolah paling lambat 14 hari sebelum berlaku.</p>
<p>{{ $c['dpo'] }} · <span style="user-select:all">{{ $c['email'] }}</span> · WhatsApp/telepon {{ $c['phone'] }}</p>
@endsection
