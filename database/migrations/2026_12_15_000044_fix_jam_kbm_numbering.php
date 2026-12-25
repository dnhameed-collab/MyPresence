<?php

use App\Support\JamKbmNumbering;
use Illuminate\Database\Migrations\Migration;

/**
 * Jam KBM lama: Apel Pagi & Pembiasaan ikut terhitung jam ke-1 dan ke-2. Dijadikan sesi non-pelajaran
 * sehingga jam ke-N di jadwal mengajar = Jam Pembelajaran N (lihat App\Support\JamKbmNumbering). Hanya data.
 */
return new class extends Migration
{
    public function up(): void
    {
        JamKbmNumbering::fix();
    }

    public function down(): void {}
};
