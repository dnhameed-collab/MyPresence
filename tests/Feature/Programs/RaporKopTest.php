<?php

namespace Tests\Feature\Programs;

use Tests\TestCase;

/** Rapor dua halaman: tanpa kop sekolah, dimulai dari judul + identitas; lembar lanjutan memakai header ringkas. */
class RaporKopTest extends TestCase
{
    public function test_tanpa_kop_dengan_header_lembar_lanjutan(): void
    {
        $s = $this->makeSchool(['subdomain' => 'smkkop', 'name' => 'SMK Contoh', 'address' => 'Jl. Merdeka 1']);
        $this->tenant()->run($s['school'], fn () => $s['classroom']->update(['homeroom_teacher_id' => $s['teacher']->id, 'grade' => 'X']));
        $this->tenant()->forget();

        $this->actingAs($s['teacher']->user)->get($this->at($s['school'], 'rapor/'.$s['classroom']->id))->assertOk()
            ->assertSeeInOrder(['<template>', 'class="ringkas"', 'data-halaman', '</template>', 'LAPORAN HASIL BELAJAR', 'Nama Peserta Didik', 'NISN', 'SMK Contoh', 'Jl. Merdeka 1'], false)
            ->assertSee('/js/rapor-cetak.js?v=', false)
            ->assertDontSee('class="kop"', false);
    }
}
