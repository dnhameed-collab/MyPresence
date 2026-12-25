<?php

namespace App\Support;

/**
 * Daftar ekstrakurikuler (menu "Ekstrakurikuler"; kunci fitur internal tetap "pembiasaan").
 * Satu-satunya tempat mengubah daftar ekskul: validasi unggahan, kategori informasi, pembina, dan aplikasi (via API).
 * Kunci maksimal 10 karakter (kolom habit_submissions.kind) dan 16 karakter (announcements.category).
 */
final class Ekskul
{
    /** kunci => nama tampil */
    public const LABELS = ['pramuka' => 'Pramuka', 'pmr' => 'PMR', 'basket' => 'Basket', 'badminton' => 'Badminton', 'volleyball' => 'Volleyball'];

    /** Sama dengan kunci LABELS (konstanta PHP tidak bisa memanggil array_keys); dijaga oleh tes. */
    public const KEYS = ['pramuka', 'pmr', 'basket', 'badminton', 'volleyball'];

    /** Ikon Tabler di sprite /pwa/ti.svg */
    public const ICONS = ['pramuka' => 'campfire', 'pmr' => 'first-aid-kit', 'basket' => 'ball-basketball', 'badminton' => 'ping-pong', 'volleyball' => 'ball-volleyball'];

    public static function has(?string $key): bool
    {
        return $key !== null && array_key_exists($key, self::LABELS);
    }
}
