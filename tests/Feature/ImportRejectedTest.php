<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Kesalahan berkas impor dari pengguna: pesan jelas (422), tidak dilaporkan sebagai error produksi. */
class ImportRejectedTest extends TestCase
{
    public function test_berkas_xlsx_rusak_ditolak_422_bukan_500(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkn7', 'plan' => 'all_service']);
        $this->tenant()->forget();
        $guru = fn () => $this->actingAs($s['teacher']->user);
        $id = $guru()->postJson($this->at($s['school'], 'api/cbt/packages'), ['name' => 'Uji', 'subject' => 'IPA'])->assertCreated()->json('id');

        // .xlsx rusak (mis. berkas lain yang diganti namanya)
        $bad = UploadedFile::fake()->createWithContent('soal.xlsx', 'bukan spreadsheet');
        $res = $guru()->post($this->at($s['school'], "api/cbt/packages/$id/import"), ['file' => $bad], ['Accept' => 'application/json']);
        $this->assertContains($res->status(), [422], 'berkas salah harus 422, bukan 500');
    }

    public function test_impor_ditolak_tidak_dilaporkan_sebagai_error(): void
    {
        $reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e::class;
        });
        Storage::fake('local');
        $s = $this->makeSchool(['subdomain' => 'smkn8']);
        $this->tenant()->forget();

        // PDF tanpa tabel jadwal → ditolak dengan pesan untuk pengguna.
        $pdf = UploadedFile::fake()->createWithContent('jadwal.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $this->actingAs($s['admin'])->post($this->at($s['school'], 'impor/schedules'), ['file' => $pdf]);
        $import = $this->tenant()->run($s['school'], fn () => \App\Models\DataImport::query()->latest('id')->first());
        $this->assertFalse($import->preview['ok']);
        $this->assertNotEmpty($import->preview['errors']);
        $this->assertNotContains(\App\Services\Import\ImportRejected::class, $reported);
    }
}
