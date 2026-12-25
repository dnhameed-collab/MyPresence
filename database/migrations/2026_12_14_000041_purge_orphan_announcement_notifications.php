<?php

use App\Models\Announcement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Bersihkan sisa pemberitahuan lonceng "Informasi …" yang informasinya sudah dihapus sebelum perbaikan 14 Des 2026
 * (dulu hapus informasi tidak ikut menghapus pemberitahuannya, sehingga masih tampil di aplikasi siswa/guru).
 * Hanya data; tidak mengubah struktur tabel. down() tidak mengembalikan apa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_notifications') && Schema::hasTable('announcements')) {
            Announcement::purgeOrphanNotifications();
        }
    }

    public function down(): void {}
};
