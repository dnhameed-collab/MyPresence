<?php

namespace App\Services\Import;

use RuntimeException;

/**
 * Berkas impor ditolak karena kesalahan pengguna (format salah, PDF hasil scan, kartu impor keliru, terlalu besar).
 * Pesannya ditampilkan apa adanya kepada admin dan TIDAK dilaporkan sebagai error produksi (tidak memicu email ops).
 */
class ImportRejected extends RuntimeException {}
