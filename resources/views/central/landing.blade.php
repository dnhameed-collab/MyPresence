@extends('central.layout')
@section('title', 'MyPresence')
@section('content')
@php
    $days = config('tenancy.trial_days');
    $quota = config('tenancy.trial_student_quota');
    $features = [
        ['qrcode', '#C9A227', 'Presensi QR real-time', 'Siswa scan QR kelas dari HP sendiri. Yang tidak scan tercatat alpa otomatis sesuai zona waktu sekolah.'],
        ['wifi', '#2F8A86', 'Sulit dicurangi', 'Hanya lewat WiFi sekolah, satu akun satu HP, dan hanya saat jam pelajaran kelasnya.'],
        ['calendar-week', '#4A78B5', 'Jadwal & jurnal mengajar', 'Jadwal KBM per jam ke-, absen masuk kelas guru, dan jurnal yang langsung siap diisi.'],
        ['chart-bar', '#B44E6A', 'Rekap & leger rapor', 'Rekap kehadiran, buku nilai, dan leger rapor siap unduh tanpa input ulang.'],
        ['device-desktop', '#8A5BA8', 'CBT & penugasan', 'Ujian berbasis komputer dan pengumpulan tugas, dikerjakan siswa dari HP.'],
        ['file-import', '#5B7FAF', 'Impor dari Excel', 'Data guru, siswa, Jam KBM, dan jadwal langsung dari format yang biasa dipakai sekolah.'],
        ['shield-lock', '#3E8E5E', 'Data terpisah per sekolah', 'Setiap sekolah hanya melihat datanya sendiri. Diuji otomatis setiap kali sistem diperbarui.'],
        ['credit-card', '#D07A2E', 'Bayar sesuai jumlah siswa', "Mulai dengan trial {$days} hari hingga {$quota} siswa, lalu bayar per siswa aktif."],
    ];
    $apps = [
        ['admin', 'shield-lock', 'Aplikasi Admin', 'Untuk operator & pimpinan sekolah', ['Kelola guru, siswa, kelas, dan jadwal', 'Pantau presensi & jurnal hari ini', 'Rekap, leger rapor, dan langganan']],
        ['guru', 'chalkboard-teacher', 'Aplikasi Guru', 'Untuk guru & wali kelas', ['Absen masuk kelas lewat QR', 'Jurnal, penugasan, buku nilai, CBT', 'Wali kelas: kas, piket, catatan kelas']],
        ['siswa', 'school', 'Aplikasi Siswa', 'Untuk peserta didik', ['Scan QR presensi dari HP', 'Tugas, ujian CBT, dan jadwal', 'Info kelas, piket, dan kas kelas']],
    ];
@endphp

<section class="lp-hero">
  <div class="lp-in lp-hero-in">
    <div class="lp-hero-copy">
      <span class="lp-pill"><x-ti n="sparkles"/> Presensi QR · Jadwal · Jurnal · Rapor · CBT</span>
      <h1>Satu portal untuk <span>kehadiran dan kegiatan</span> sekolahmu</h1>
      <p class="lead">Siswa scan QR kelas dari HP sendiri, di WiFi sekolah, saat jam pelajaran. Guru dan wali kelas langsung melihat rekap, dan yang tidak scan tercatat alpa otomatis.</p>
      <div class="lp-cta">
        <a class="btn nf lp-lg" href="{{ route('central.register') }}">Coba gratis {{ $days }} hari <x-ti n="arrow-right"/></a>
        <a class="btn o nf lp-lg" href="#masuk">Sudah terdaftar? Masuk</a>
      </div>
      <ul class="lp-trust">
        <li><x-ti n="circle-check"/> Trial {{ $days }} hari, hingga {{ $quota }} siswa</li>
        <li><x-ti n="circle-check"/> Tanpa instal: jalan di HP & laptop</li>
        <li><x-ti n="circle-check"/> Data tiap sekolah terpisah</li>
      </ul>
    </div>

    <form class="card lp-login" id="masuk" method="post" action="{{ route('central.go') }}">
      @csrf
      <div class="lp-login-h"><span class="lp-login-ic"><x-ti n="building"/></span><div><b>Masuk ke portal sekolah</b><p class="mu">Setiap sekolah punya link portal sendiri.</p></div></div>
      <label for="sd">Link portal sekolah</label>
      <div class="suffix"><input id="sd" name="subdomain" value="{{ old('subdomain') }}" placeholder="smkn1-contoh" required autocomplete="off"><span>.{{ config('tenancy.central_domain') }}</span></div>
      @error('subdomain')<div class="err">{{ $message }}</div>@enderror
      <button class="btn w" type="submit">Buka portal sekolah</button>
      <div class="or">atau</div>
      <a class="btn o w nf" href="{{ route('central.code', 'app') }}" style="margin-top:0"><x-ti n="key"/> Guru & siswa: masuk dengan kode sekolah</a>
      <p class="mu lp-login-note">Belum punya akun sekolah? <a href="{{ route('central.register') }}">Daftar gratis</a></p>
    </form>
  </div>
</section>

<section class="lp-sec" id="fitur">
  <div class="lp-in">
    <div class="lp-head">
      <span class="lp-kick">Fitur</span>
      <h2>Semua yang dibutuhkan sekolah, dalam satu aplikasi</h2>
      <p class="mu">Dari gerbang pagi sampai rapor akhir semester, tercatat rapi dan otomatis.</p>
    </div>
    <div class="lp-feat">
      @foreach ($features as [$ic, $c, $t, $d])
        <div class="lp-fcard" style="--t:{{ $c }}"><span class="lp-fic"><x-ti :n="$ic"/></span><b>{{ $t }}</b><p>{{ $d }}</p></div>
      @endforeach
    </div>
  </div>
</section>

<section class="lp-sec lp-alt" id="aplikasi">
  <div class="lp-in">
    <div class="lp-head">
      <span class="lp-kick">Tiga aplikasi</span>
      <h2>Satu sistem, aplikasi khusus untuk tiap peran</h2>
      <p class="mu">Bisa dipasang di layar utama HP seperti aplikasi biasa, tanpa lewat Play Store.</p>
    </div>
    <div class="lp-apps">
      @foreach ($apps as [$k, $ic, $t, $s, $items])
        <div class="lp-app lp-app-{{ $k }}">
          <span class="lp-app-ic"><x-ti :n="$ic"/></span>
          <b>{{ $t }}</b><span class="mu">{{ $s }}</span>
          <ul>@foreach ($items as $it)<li><x-ti n="check"/>{{ $it }}</li>@endforeach</ul>
          <a class="lp-app-go" href="{{ route('central.code', $k) }}">Masuk {{ strtolower($t) }} <x-ti n="arrow-right"/></a>
        </div>
      @endforeach
    </div>
  </div>
</section>

<section class="lp-sec" id="mulai">
  <div class="lp-in">
    <div class="lp-head">
      <span class="lp-kick">Cara mulai</span>
      <h2>Siap dipakai dalam satu hari</h2>
    </div>
    <ol class="lp-steps">
      <li><span class="lp-n">1</span><b>Daftarkan sekolah</b><p>Isi data sekolah dan admin. Portal langsung aktif di alamatnya sendiri.</p></li>
      <li><span class="lp-n">2</span><b>Impor data dari Excel</b><p>Jam KBM, data siswa, data guru, dan jadwal pelajaran sekali unggah.</p></li>
      <li><span class="lp-n">3</span><b>Cetak QR & mulai</b><p>Daftarkan WiFi sekolah, tempel QR di kelas, dan presensi berjalan.</p></li>
    </ol>
  </div>
</section>

<section class="lp-in lp-band">
  <div>
    <h2>Mulai digitalisasi sekolahmu hari ini</h2>
    <p>Gratis {{ $days }} hari hingga {{ $quota }} siswa. Tidak perlu kartu kredit.</p>
  </div>
  <div class="lp-cta">
    <a class="btn nf lp-lg lp-gold" href="{{ route('central.register') }}">Daftar sekolah gratis</a>
    <a class="btn o nf lp-lg lp-ghost" href="#masuk">Masuk ke sekolah</a>
  </div>
</section>
@endsection
