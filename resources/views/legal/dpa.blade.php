@extends('legal.layout', ['key' => 'dpa'])
@section('doc')
@php $c = config('legal.company'); $r = config('legal.retention'); $keep = (int) config('tenancy.backup_keep'); @endphp
<p>Perjanjian ini ("Perjanjian") mengatur pemrosesan data pribadi warga sekolah oleh MyPresence atas nama sekolah. Perjanjian ini dibuat berdasarkan Pasal 51 Undang-Undang Nomor 27 Tahun 2022 tentang Pelindungan Data Pribadi (UU PDP) dan ketentuan perjanjian pengendali–prosesor dalam PP Nomor 33 Tahun 2026.</p>

<h2>1. Para pihak</h2>
<ul>
<li><b>Pengendali Data ("Sekolah"):</b> sekolah pengguna MyPresence, diwakili admin yang berwenang dan menyetujui Perjanjian ini secara elektronik.</li>
<li><b>Prosesor Data ("Penyedia"):</b> {{ $c['owner'] }}, pemilik {{ $c['form'] }} {{ $c['name'] }}, NIB {{ $c['nib'] }}, beralamat di {{ $c['address'] }}, terdaftar sebagai PSE Lingkup Privat nomor {{ $c['pse'] }}.</li>
</ul>
<p>Sekolah menentukan tujuan dan cara pemrosesan. Penyedia memproses data hanya untuk menjalankan layanan yang dipesan Sekolah.</p>

<h2>2. Definisi dan ruang lingkup</h2>
<p>Istilah data pribadi, data pribadi spesifik, pemrosesan, pengendali, prosesor, subjek data, dan kegagalan pelindungan data pribadi mengikuti UU PDP. <b>Data Sekolah</b> adalah semua data pribadi yang dimasukkan Sekolah atau warga sekolah ke MyPresence. <b>Subprosesor</b> adalah pihak lain yang dilibatkan Penyedia untuk ikut memproses Data Sekolah.</p>
<table><tr><th>Unsur</th><th>Rincian</th></tr>
<tr><td>Subjek data</td><td class="wrap">Siswa (sebagian besar anak di bawah 18 tahun), orang tua/wali, guru, pegawai, admin sekolah</td></tr>
<tr><td>Jenis data</td><td class="wrap">Sebagaimana bagian 2 <a href="{{ route('legal.show', 'kebijakan-privasi') }}">Kebijakan Privasi</a></td></tr>
<tr><td>Data spesifik</td><td class="wrap">Data anak. Tidak ada data biometrik di server (passkey menyimpan biometrik di perangkat)</td></tr>
<tr><td>Tujuan</td><td class="wrap">Presensi, jadwal, administrasi pembelajaran, penilaian dan rapor, informasi sekolah, keamanan akun, dukungan teknis, backup</td></tr>
<tr><td>Lokasi</td><td class="wrap">Server di Indonesia (data center Jabodetabek)</td></tr>
<tr><td>Lama</td><td class="wrap">Selama berlangganan, ditambah masa ekspor dan penghapusan (bagian 6)</td></tr></table>
<p>Data akun admin untuk tagihan dan dukungan, serta log keamanan platform, dikendalikan Penyedia sendiri dan diatur dalam Kebijakan Privasi. Bila ada perbedaan dengan Syarat Layanan tentang data pribadi, Perjanjian ini yang berlaku.</p>

<h2>3. Kewajiban Penyedia</h2>
<ol>
<li>Memproses Data Sekolah <b>hanya atas perintah tertulis Sekolah</b>, yaitu penggunaan fitur MyPresence dan permintaan resmi admin. Bila suatu perintah menurut Penyedia melanggar hukum, Penyedia memberi tahu Sekolah dan boleh menundanya.</li>
<li>Tidak menjual Data Sekolah, tidak memakainya untuk iklan, profil komersial, atau pelatihan model kecerdasan buatan, dan tidak menggabungkannya dengan data sekolah lain.</li>
<li>Memastikan setiap orang yang diberi akses terikat kewajiban kerahasiaan yang tetap berlaku setelah hubungan kerja berakhir.</li>
<li>Membuka Data Sekolah hanya untuk dukungan yang diminta, perbaikan gangguan, atau insiden. Akses bantuan wajib disertai alasan, bersifat sementara, tercatat, dan terlihat oleh admin di Log Akses.</li>
<li>Menerapkan langkah keamanan sekurang-kurangnya: HTTPS, kata sandi ber-hash, verifikasi dua langkah wajib untuk super-admin dan tersedia (dengan passkey) untuk admin sekolah, pemisahan data per sekolah yang diuji otomatis, pembatasan perangkat dan percobaan login, Content Security Policy, backup harian terenkripsi, dan pencatatan akses tim.</li>
<li>Menyimpan Data Sekolah di server di Indonesia dan mencatat kegiatan pemrosesan atas nama Sekolah.</li>
</ol>

<h2>4. Kewajiban Sekolah</h2>
<ol>
<li>Memiliki dasar pemrosesan yang sah, termasuk memberi tahu orang tua/wali dan <b>memperoleh persetujuan mereka bila diperlukan</b> untuk data siswa yang masih anak, serta mencatat buktinya di menu Data &amp; Privasi.</li>
<li>Hanya memasukkan data yang diperlukan dan menjaga akurasinya; tidak memasukkan data kesehatan, keuangan keluarga, atau data spesifik lain kecuali benar-benar perlu.</li>
<li>Mengatur hak akses admin, guru, dan wali kelas; menjaga kata sandi; menonaktifkan akun yang tidak lagi berhak.</li>
</ol>

<h2>5. Subprosesor, insiden, hak subjek data, dan audit</h2>
<ol>
<li><b>Subprosesor.</b> Sekolah menyetujui subprosesor yang tercantum di Kebijakan Privasi bagian 5. Penyedia memberi tahu admin paling lambat 14 hari sebelum menambah atau mengganti subprosesor. Sekolah boleh menolak dengan alasan wajar; bila tidak ada jalan keluar, Sekolah boleh berhenti berlangganan dan mendapat pengembalian biaya sisa masa yang belum dipakai. Penyedia mengikat subprosesor dengan kewajiban setara dan tetap bertanggung jawab atasnya.</li>
<li><b>Kegagalan pelindungan data.</b> Penyedia memberi tahu admin Sekolah tanpa penundaan, paling lambat 24 jam setelah dipastikan, memuat data dan jumlah subjek terdampak, waktu dan cara kejadian, langkah penanganan, dan kontak Pejabat PDP. Penyedia membantu Sekolah memberi tahu subjek data dan lembaga dalam 3×24 jam (Pasal 46 UU PDP), dan tidak mengumumkan insiden ke publik tanpa persetujuan Sekolah kecuali diwajibkan hukum.</li>
<li><b>Hak subjek data.</b> Permintaan yang diterima langsung oleh Penyedia diteruskan ke Sekolah dalam 1×24 jam. Penyedia membantu Sekolah memenuhi permintaan akses, salinan, perbaikan, penghapusan, dan pembatasan, termasuk lewat fitur ekspor dan hapus.</li>
<li><b>Penilaian dampak.</b> Penyedia memberi informasi yang diperlukan Sekolah untuk penilaian dampak pelindungan data pribadi (Pasal 34 UU PDP).</li>
<li><b>Audit.</b> Sekolah boleh meminta bukti kepatuhan sekali setahun, atau kapan saja setelah insiden. Penyedia menjawab tertulis dalam 14 hari kerja: ringkasan langkah keamanan, log akses tim atas data Sekolah tersebut, dan daftar subprosesor.</li>
</ol>

<h2>6. Pengembalian dan penghapusan data</h2>
<ol>
<li>Sekolah dapat mengekspor seluruh datanya kapan saja dalam format Excel.</li>
<li>Setelah langganan berakhir, admin masih dapat mengekspor data selama {{ $r['export_days_after_end'] }} hari. Setelah itu sistem menghapus seluruh Data Sekolah dan berkasnya secara otomatis, didahului peringatan kepada admin paling lambat 7 hari sebelumnya, lalu mencatat penghapusan tersebut. Penghapusan lebih cepat dapat diminta Sekolah dan dilakukan setelah konfirmasi admin. Penghapusan otomatis dapat ditahan bila ada kewajiban hukum, misalnya sengketa atau permintaan aparat.</li>
<li>Salinan di backup{{ config('tenancy.backup_offsite_disk') ? ', termasuk salinan di luar server,' : '' }} terhapus mengikuti rotasi, paling lama {{ $keep }} hari setelahnya. Atas permintaan, Penyedia memberikan berita acara penghapusan.</li>
<li>Penyedia hanya menyimpan data yang wajib disimpan menurut hukum, seperti faktur, selama kewajiban itu berlaku.</li>
</ol>

<h2>7. Tanggung jawab, perubahan, dan sengketa</h2>
<p>Setiap pihak bertanggung jawab atas pelanggaran UU PDP yang disebabkan tindakannya sendiri. Penyedia tidak bertanggung jawab atas kerugian akibat perintah Sekolah, kata sandi yang dibocorkan pihak sekolah, atau data yang dimasukkan Sekolah tanpa dasar sah. Tanggung jawab ganti rugi Penyedia dibatasi sebesar biaya langganan yang dibayar Sekolah dalam 12 bulan terakhir, kecuali karena kesengajaan atau kelalaian berat Penyedia.</p>
<p>Perubahan material Perjanjian ini diberitahukan paling lambat 30 hari sebelum berlaku dan memerlukan persetujuan ulang admin. Perjanjian tunduk pada hukum Republik Indonesia. Sengketa diselesaikan lebih dulu secara musyawarah dalam 30 hari; bila tidak selesai, melalui {{ $c['court'] }}.</p>
<p>Persetujuan dilakukan secara elektronik oleh admin Sekolah yang berwenang dan dicatat beserta nama, jabatan, waktu, dan alamat IP. Sekolah yang memerlukan dokumen bertanda tangan basah dapat memintanya ke {{ $c['email'] }}.</p>
@endsection
