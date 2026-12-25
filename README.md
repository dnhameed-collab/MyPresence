# cpanel-vendor

Berisi `vendor/` produksi MyPresence (tanpa paket dev) untuk hosting cPanel yang memblokir `proc_open`.
Nama berkas = 12 karakter awal hash git `composer.lock` di branch master.
Dibuat oleh `deploy/scripts/build-cpanel-vendor.sh`, dipakai oleh `deploy/cpanel/update-from-github.sh`. Jangan diubah manual.
