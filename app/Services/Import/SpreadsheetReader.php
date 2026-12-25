<?php

namespace App\Services\Import;

use DateInterval;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * Membaca .xlsx / .csv (dan PDF jadwal aSc, lihat TimetablePdfReader) menjadi [nama sheet => baris[] => sel[]].
 * Sel berupa string yang sudah di-trim, atau DateTimeInterface/DateInterval untuk tanggal & jam.
 */
class SpreadsheetReader
{
    public const MAX_ROWS = 20000;

    /**
     * @param  bool  $computed  true: sel rumus dibaca sebagai hasil terakhir yang disimpan Excel (bukan teks rumusnya).
     * @return array<string, list<list<string|DateTimeInterface|DateInterval>>>
     */
    public function read(string $path, string $extension, bool $computed = false): array
    {
        $ext = strtolower($extension);

        if ($ext === 'pdf') {
            return (new TimetablePdfReader)->read($path); // jadwal cetakan aSc Timetables
        }
        if ($ext === 'csv') {
            $reader = new CsvReader($this->csvOptions($path));
        } elseif ($ext === 'xlsx') {
            $reader = new XlsxReader;
        } else {
            throw new ImportRejected('Format file tidak didukung. Simpan ulang sebagai .xlsx atau CSV.');
        }

        $sheets = [];
        $count = 0;

        try {
            $reader->open($path);
            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $rows = [];
                    foreach ($sheet->getRowIterator() as $row) {
                        if (++$count > self::MAX_ROWS) {
                            throw new ImportRejected('File terlalu besar (lebih dari '.self::MAX_ROWS.' baris).');
                        }
                        $rows[] = $computed
                            ? array_map(fn ($c) => $this->cell($c instanceof FormulaCell ? $c->getComputedValue() : $c->getValue()), $row->getCells())
                            : array_map(fn ($v) => $this->cell($v), $row->toArray());
                    }
                    $sheets[$sheet->getName()] = $rows;
                }
            } finally {
                $reader->close();
            }
        } catch (ImportRejected $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Berkas rusak / bukan .xlsx asli / dikunci sandi: kesalahan berkas pengguna, bukan error server.
            throw new ImportRejected('File tidak bisa dibaca. Pastikan formatnya .xlsx atau CSV asli, tidak rusak, dan tidak dikunci kata sandi.', 0, $e);
        }

        return $sheets;
    }

    private function cell(mixed $v): string|DateTimeInterface|DateInterval
    {
        if ($v instanceof DateTimeInterface || $v instanceof DateInterval) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v) {
            $v = (int) $v; // 1001.0 → "1001"
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $v));
    }

    /** CSV dari Excel Indonesia sering memakai titik koma. */
    private function csvOptions(string $path): CsvOptions
    {
        $o = new CsvOptions;
        $first = (string) fgets(fopen($path, 'r'));
        $o->FIELD_DELIMITER = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

        return $o;
    }
}
