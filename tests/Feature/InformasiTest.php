<?php

namespace Tests\Feature;

use App\Models\Announcement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Informasi per bidang (Kepegawaian, Kesiswaan, Kurikulum, Humas, Sarpras): ditulis koordinator pilihan admin; lampiran denah Sarpras; ubah nama admin. */
class InformasiTest extends TestCase
{
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->s = $this->makeSchool(['subdomain' => 'smkn1']);
        $this->tenant()->forget();
    }

    private function api(string $p): string
    {
        return $this->at($this->s['school'], 'api/'.$p);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('denah-ruang-kelas.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    public function test_hanya_koordinator_bidang_yang_menulis_informasi(): void
    {
        $admin = $this->s['admin'];
        $t = $this->s['teacher'];
        $post = fn ($u, array $d, $file = null) => $this->actingAs($u)->post($this->api('announcements'), $d + ($file ? ['file' => $file] : []), ['Accept' => 'application/json']);
        $sarpras = ['title' => 'Denah kelas baru', 'body' => 'Lihat lampiran.', 'audience' => 'semua', 'category' => 'sarpras'];

        // Admin & guru biasa tidak bisa menulis; siswa tidak punya akses.
        $post($admin, $sarpras)->assertForbidden();
        $post($t->user, $sarpras)->assertForbidden();
        $post($this->s['student']->user, $sarpras)->assertForbidden();

        // Admin menunjuk guru sebagai koordinator Sarpras & Kepegawaian.
        $this->actingAs($admin)->putJson($this->api('info-coordinators/sarpras'), ['teacher_id' => $t->id])->assertOk();
        $this->actingAs($admin)->putJson($this->api('info-coordinators/kepegawaian'), ['teacher_id' => $t->id])->assertOk();
        $this->actingAs($t->user)->getJson($this->api('info-coordinators'))->assertJsonPath('mine', ['kepegawaian', 'sarpras'])->assertJsonPath('sarpras.name', $t->name);
        $this->actingAs($this->s['student']->user)->getJson($this->api('info-coordinators'))->assertOk()->assertJsonPath('mine', []);

        $post($t->user, $sarpras, $this->pdf())->assertCreated();
        $post($t->user, ['title' => 'Batas berkas PAK', 'body' => 'Jumat.', 'audience' => 'guru', 'category' => 'kepegawaian'])->assertCreated();
        $post($t->user, ['title' => 'X', 'body' => 'Y', 'audience' => 'semua', 'category' => 'humas'])->assertForbidden(); // bukan koordinator Humas
        $post($t->user, ['title' => 'X', 'body' => 'Y', 'audience' => 'semua', 'category' => 'pramuka'])->assertForbidden(); // bukan pembina Pramuka (informasi Pramuka ditulis dari menu Pembiasaan)
        $post($t->user, ['title' => 'X', 'body' => 'Y', 'audience' => 'semua', 'category' => 'kepegawaian'], $this->pdf())->assertUnprocessable()->assertJsonValidationErrors('file'); // lampiran hanya Sarpras

        $row = $this->actingAs($admin)->getJson($this->api('announcements?category=sarpras'))->assertOk()->assertJsonCount(1)->json('0');
        $this->assertSame('PDF', $row['file_type']);
        $this->assertFalse($row['can_delete']); // admin hanya membaca
        $this->actingAs($this->s['student']->user)->getJson($this->api('announcements'))->assertJsonCount(1); // info "guru saja" tidak tampil ke siswa
        $this->actingAs($admin)->getJson($this->api('announcements?category=kepegawaian'))->assertJsonPath('0.category_label', 'Kepegawaian')->assertJsonPath('0.coordinator', $t->name);

        // Hapus: admin ditolak; koordinator boleh, berkas ikut terhapus.
        $path = $this->tenant()->run($this->s['school'], fn () => Announcement::query()->where('category', 'sarpras')->value('file_path'));
        $this->actingAs($admin)->deleteJson($this->api('announcements/'.$row['id']))->assertForbidden();
        Storage::disk('local')->assertExists($path);
        $this->actingAs($t->user)->deleteJson($this->api('announcements/'.$row['id']))->assertNoContent();
        Storage::disk('local')->assertMissing($path);

        // Bidang tak dikenal / guru sekolah lain ditolak; guru tidak bisa mengatur koordinator.
        $this->actingAs($admin)->putJson($this->api('info-coordinators/umum'), ['teacher_id' => $t->id])->assertNotFound();
        $this->actingAs($admin)->putJson($this->api('info-coordinators/humas'), ['teacher_id' => 999999])->assertNotFound();
        $this->actingAs($t->user)->putJson($this->api('info-coordinators/humas'), ['teacher_id' => $t->id])->assertForbidden();
    }

    public function test_admin_bisa_mengubah_nama_sendiri_guru_tidak(): void
    {
        $this->actingAs($this->s['admin'])->putJson($this->api('me/name'), ['name' => '  Didik   Nasrul '])->assertOk()->assertJsonPath('user.name', 'Didik Nasrul');
        $this->actingAs($this->s['admin'])->putJson($this->api('me/name'), ['name' => '12345'])->assertUnprocessable();
        $this->actingAs($this->s['teacher']->user)->putJson($this->api('me/name'), ['name' => 'Guru Baru'])->assertForbidden();
    }

    public function test_koordinator_melihat_dan_mengedit_postingan_sendiri(): void
    {
        $t = $this->s['teacher'];
        $this->actingAs($this->s['admin'])->putJson($this->api('info-coordinators/kesiswaan'), ['teacher_id' => $t->id])->assertOk();
        $this->actingAs($t->user)->postJson($this->api('announcements'), ['title' => 'Lomba', 'body' => 'Pendaftaran *dibuka*', 'audience' => 'semua', 'category' => 'kesiswaan'])->assertCreated();
        $a = $this->actingAs($t->user)->getJson($this->api('announcements?category=kesiswaan'))->assertJsonPath('0.mine', true)->assertJsonPath('0.can_edit', true)->json('0');

        $this->actingAs($t->user)->putJson($this->api('announcements/'.$a['id']), ['title' => 'Lomba 17-an', 'body' => 'Pendaftaran _ditutup_ Jumat', 'audience' => 'siswa'])->assertOk();
        $this->actingAs($this->s['student']->user)->getJson($this->api('announcements?category=kesiswaan'))
            ->assertJsonPath('0.title', 'Lomba 17-an')->assertJsonPath('0.can_edit', false)->assertJsonPath('0.mine', false);
        $this->actingAs($this->s['student']->user)->putJson($this->api('announcements/'.$a['id']), ['title' => 'X', 'body' => 'Y', 'audience' => 'semua'])->assertForbidden();
        $this->actingAs($this->s['admin'])->putJson($this->api('announcements/'.$a['id']), ['title' => 'X', 'body' => 'Y', 'audience' => 'semua'])->assertForbidden(); // admin hanya membaca

        // Agenda: guru koordinator agenda bisa mengubah isi, bukan koordinatornya.
        $this->actingAs($this->s['admin'])->putJson($this->api('agenda/sekolah'), ['title' => 'Agenda', 'body' => 'Senin', 'coordinator_id' => $t->id])->assertOk();
        $this->actingAs($t->user)->getJson($this->api('agenda'))->assertJsonPath('sekolah.can_edit', true)->assertJsonPath('briefing.can_edit', false);
        $this->actingAs($t->user)->putJson($this->api('agenda/sekolah'), ['title' => 'Agenda Nov', 'body' => 'Selasa rapat', 'coordinator_id' => null])->assertOk();
        $this->actingAs($t->user)->getJson($this->api('agenda'))->assertJsonPath('sekolah.page.title', 'Agenda Nov')->assertJsonPath('sekolah.page.coordinator.id', $t->id);
        $this->actingAs($t->user)->putJson($this->api('agenda/briefing'), ['title' => 'B', 'body' => 'C'])->assertForbidden();
    }

    public function test_hapus_informasi_ikut_menghapus_pemberitahuan_lonceng_siswa(): void
    {
        $t = $this->s['teacher'];
        $st = $this->s['student']->user;
        $this->actingAs($this->s['admin'])->putJson($this->api('info-coordinators/kesiswaan'), ['teacher_id' => $t->id])->assertOk();
        $this->actingAs($t->user)->postJson($this->api('announcements'), ['title' => 'Libur', 'body' => 'Besok libur', 'audience' => 'semua', 'category' => 'kesiswaan'])->assertCreated();
        $this->actingAs($t->user)->postJson($this->api('announcements'), ['title' => 'Lomba', 'body' => 'Daftar', 'audience' => 'semua', 'category' => 'kesiswaan'])->assertCreated();
        $L = $this->actingAs($st)->getJson($this->api('announcements'))->assertJsonCount(2)->json();
        $this->actingAs($st)->getJson($this->api('notifications'))->assertJsonCount(2, 'items')->assertJsonPath('unread', 2);

        // Edit judul → lonceng ikut berganti judul.
        $this->actingAs($t->user)->putJson($this->api('announcements/'.$L[1]['id']), ['title' => 'Libur nasional', 'body' => 'Besok libur', 'audience' => 'semua'])->assertOk();
        $this->assertContains('Informasi Kesiswaan: Libur nasional', $this->actingAs($st)->getJson($this->api('notifications'))->json('items.*.title'));

        // Hapus → hilang dari dashboard & lonceng siswa; informasi lain tetap.
        $this->actingAs($t->user)->deleteJson($this->api('announcements/'.$L[1]['id']))->assertNoContent();
        $this->actingAs($st)->getJson($this->api('announcements'))->assertJsonCount(1)->assertJsonPath('0.title', 'Lomba');
        $this->actingAs($st)->getJson($this->api('notifications'))->assertJsonCount(1, 'items')->assertJsonPath('items.0.title', 'Informasi Kesiswaan: Lomba');
        $this->assertSame('Informasi Kesiswaan: Lomba', $this->actingAs($st)->getJson($this->api('notifications/latest'))->json('item.title'));

        // Sisa lama (sebelum perbaikan, tanpa info=ID) dari informasi yang sudah dihapus → disapu migrasi; milik informasi yang masih ada aman.
        $sid = $this->s['school']->id;
        $row = fn ($title, $at) => ['school_id' => $sid, 'user_id' => $st->id, 'type' => 'announcement', 'title' => $title, 'url' => '/siswa#/dash', 'created_at' => $at, 'updated_at' => $at];
        \DB::table('user_notifications')->insert([$row('Informasi Kesiswaan: Upacara', now()->subDays(3)), $row('Informasi Kesiswaan: Lomba', now()->subDays(3))]);
        $this->assertSame(1, Announcement::purgeOrphanNotifications($sid));
        $this->assertSame(['Informasi Kesiswaan: Lomba', 'Informasi Kesiswaan: Lomba'], \DB::table('user_notifications')->where('user_id', $st->id)->orderBy('id')->pluck('title')->all());
    }

    public function test_kepegawaian_hanya_tampil_di_portal_guru(): void
    {
        $t = $this->s['teacher'];
        $st = $this->s['student']->user;
        $this->actingAs($this->s['admin'])->putJson($this->api('info-coordinators/kepegawaian'), ['teacher_id' => $t->id])->assertOk();
        // Walau dikirim "Guru dan siswa", Kepegawaian selalu disimpan untuk guru saja.
        $this->actingAs($t->user)->postJson($this->api('announcements'), ['title' => 'Berkas PAK', 'body' => 'Kumpulkan Jumat', 'audience' => 'semua', 'category' => 'kepegawaian'])->assertCreated();
        $this->actingAs($t->user)->getJson($this->api('announcements?category=kepegawaian'))->assertJsonCount(1)->assertJsonPath('0.audience', 'guru');
        $this->actingAs($st)->getJson($this->api('announcements'))->assertJsonCount(0);
        $this->actingAs($st)->getJson($this->api('announcements?category=kepegawaian'))->assertJsonCount(0);
        $this->actingAs($st)->getJson($this->api('notifications'))->assertJsonCount(0, 'items');

        // Data lama berujuk siswa tetap tidak tampil di portal siswa.
        Announcement::query()->withoutGlobalScopes()->update(['audience' => 'semua']);
        $this->actingAs($st)->getJson($this->api('announcements'))->assertJsonCount(0);
    }

    public function test_informasi_siswa_saja_terlihat_koordinator_dan_bisa_dihapus(): void
    {
        $t = $this->s['teacher'];
        $st = $this->s['student']->user;
        $this->actingAs($this->s['admin'])->putJson($this->api('info-coordinators/kurikulum'), ['teacher_id' => $t->id])->assertOk();
        $this->actingAs($t->user)->postJson($this->api('announcements'), ['title' => 'Classmeeting', 'body' => 'Senin', 'audience' => 'siswa', 'category' => 'kurikulum'])->assertCreated();
        $this->actingAs($st)->getJson($this->api('announcements'))->assertJsonCount(1);

        // Dulu: koordinator tidak melihat informasi "Siswa saja" miliknya → tidak bisa menghapus, tetap di dashboard siswa.
        $row = $this->actingAs($t->user)->getJson($this->api('announcements?category=kurikulum'))->assertJsonCount(1)
            ->assertJsonPath('0.audience', 'siswa')->assertJsonPath('0.can_delete', true)->json('0');
        $this->actingAs($t->user)->getJson($this->api('announcements'))->assertJsonCount(0); // dashboard guru tetap tanpa info siswa
        $this->actingAs($t->user)->deleteJson($this->api('announcements/'.$row['id']))->assertNoContent();
        $this->actingAs($st)->getJson($this->api('announcements'))->assertJsonCount(0);
        $this->actingAs($st)->getJson($this->api('notifications'))->assertJsonCount(0, 'items');
    }
}
