<?php

namespace App\Support;

use Dotenv\Dotenv;

/**
 * Membaca satu nilai .env yang memang diisi pengguna sesaat sebelum menjalankan perintah (mis. SUPERADMIN_PASSWORD
 * untuk instalasi cPanel lewat Cron).
 *
 * Bila config sudah di-cache (`php artisan optimize`, dijalankan deploy.sh), Laravel tidak memuat .env sama sekali,
 * sehingga env() bernilai null. Karena itu nilainya dibaca langsung dari berkas .env bila env() kosong.
 */
final class EnvFile
{
    public static function get(string $key): ?string
    {
        $value = env($key);
        if ($value !== null && $value !== '') {
            return (string) $value;
        }

        $path = app()->environmentFilePath();
        if (! is_file($path)) {
            return null;
        }
        $values = Dotenv::parse((string) file_get_contents($path));

        return isset($values[$key]) && $values[$key] !== '' ? (string) $values[$key] : null;
    }
}
