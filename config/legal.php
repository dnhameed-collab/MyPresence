<?php

/*
| Dokumen hukum MyPresence. Naikkan 'version' setiap isi dokumen berubah secara material:
| admin sekolah akan diminta menyetujui ulang Perjanjian Pemrosesan Data (DPA).
|
| Dasar: UU 27/2022 (PDP), PP 71/2019 (PSTE), PP 33/2026 (pelaksanaan UU PDP, berlaku 16 Jan 2027).
| Identitas penyelenggara sengaja ditulis di sini (bukan .env) agar nilai lama di .env tidak menimpanya.
| LEGAL_DRAFT=true menampilkan pita "Draf" di halaman publik. Set false di .env setelah teks final.
*/

return [
    'draft' => (bool) env('LEGAL_DRAFT', true),

    // Tanggal berlaku versi saat ini (dipakai bila dokumen tidak punya 'effective' sendiri).
    'effective_date' => '2026-12-20',

    'company' => [
        'name' => 'MyPresence by Parama',
        'owner' => 'Didik Nasrul Hamid',
        'form' => 'usaha perorangan',
        'nib' => '0611260100236',
        'kbli' => '62199',
        'pse' => '20261219-0HWAU',
        'address' => 'Jl. Kemerdekaan Timur No. 146 RT 003/RW 006, Kesugihan, Kab. Cilacap, Jawa Tengah 53274',
        'email' => 'dn.hameed@gmail.com',
        'phone' => '0821-2577-8389',
        'dpo' => 'Didik Nasrul Hamid (Pejabat Pelindungan Data Pribadi)',
        'court' => 'Pengadilan Negeri Cilacap',
    ],

    'documents' => [
        'terms' => ['title' => 'Syarat Layanan', 'slug' => 'syarat-layanan', 'version' => '1.0'],
        'privacy' => ['title' => 'Kebijakan Privasi', 'slug' => 'kebijakan-privasi', 'version' => '2.0'],
        'dpa' => ['title' => 'Perjanjian Pemrosesan Data Pribadi', 'slug' => 'perjanjian-pemrosesan-data', 'version' => '2.0'],
    ],

    // Masa simpan. Angka di sini harus sama dengan perilaku server (lihat config/tenancy.php & routes/console.php).
    'retention' => [
        'export_days_after_end' => 30,   // masa unduh setelah langganan berakhir, lalu dihapus tim MyPresence setelah konfirmasi
        'app_log_days' => 14,            // log harian Laravel
        'import_days' => 7,              // berkas impor Excel & daftar password awal (imports:prune)
        'invoice_years' => 10,           // faktur & bukti bayar (kewajiban pembukuan)
    ],

    // Subprosesor (pihak ketiga yang ikut memproses data). Perbarui DAN beri tahu admin sekolah 14 hari sebelum berubah.
    'subprocessors' => array_values(array_filter([
        ['name' => 'PT Rumahweb Indonesia', 'purpose' => 'Hosting server, database, penyimpanan berkas dan backup', 'location' => 'Indonesia (data center Jabodetabek)'],
        ['name' => 'Cloudflare, Inc.', 'purpose' => 'DNS, CDN, dan penyaringan serangan. Lalu lintas web dibuka di server Cloudflare untuk disaring, lalu dienkripsi ulang', 'location' => 'Jaringan global (bisa di luar Indonesia)'],
        ['name' => 'Layanan push peramban (Google, Apple, Mozilla)', 'purpose' => 'Mengantar sinyal notifikasi tanpa isi ke HP. Isi notifikasi diambil HP langsung dari server MyPresence', 'location' => 'Luar Indonesia'],
        env('BACKUP_OFFSITE_DISK') ? ['name' => env('BACKUP_S3_PROVIDER', '[penyedia penyimpanan backup]'), 'purpose' => 'Salinan backup terenkripsi (AES-256) di luar server utama', 'location' => env('BACKUP_S3_LOCATION', 'Indonesia')] : null,
        env('SUBPROCESSOR_EMAIL') ? ['name' => env('SUBPROCESSOR_EMAIL'), 'purpose' => 'Email verifikasi & reset password (alamat email dan nama admin/guru)', 'location' => env('SUBPROCESSOR_EMAIL_LOCATION', '-')] : null,
        env('PAYMENT_GATEWAY', 'manual') !== 'manual' ? ['name' => ucfirst((string) env('PAYMENT_GATEWAY')), 'purpose' => 'Pembayaran langganan (data penagihan sekolah, bukan data siswa)', 'location' => 'Indonesia'] : null,
    ])),
];
