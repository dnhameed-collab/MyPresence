<?php

use App\Models\Announcement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Informasi Kepegawaian kini khusus portal guru: tujuan lama "semua"/"siswa" dijadikan "guru",
 * dan pemberitahuan lonceng Kepegawaian di akun siswa dihapus. Hanya data; down() tidak mengembalikan apa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('announcements')) {
            return;
        }
        DB::table('announcements')->whereIn('category', Announcement::STAFF_ONLY)->where('audience', '!=', 'guru')->update(['audience' => 'guru']);
        if (Schema::hasTable('user_notifications')) {
            DB::table('user_notifications')->where('type', 'announcement')->where('title', 'like', 'Informasi Kepegawaian:%')
                ->whereIn('user_id', DB::table('users')->where('role', 'student')->select('id'))->delete();
        }
    }

    public function down(): void {}
};
