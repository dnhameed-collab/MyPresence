@props(['school'])
{{-- Identitas sekolah di kolom formulir masuk: nama + status verifikasi. --}}
@php($logo = app(\App\Tenancy\TenantFiles::class)->url($school->logo_path, 120))
<div class="lc-school"><span class="ic">@if ($logo)<img src="{{ $logo }}" alt="">@else<x-ti n="school" />@endif</span><div><span class="nm">{{ $school->name }}</span>@if ($school->isVerified())<span class="vb ok"><x-ti n="circle-check" /> Sekolah terverifikasi ParamaEdu.Tech</span>@else<span class="vb wr"><x-ti n="alert-triangle" /> Belum terverifikasi · hanya admin yang bisa masuk</span>@endif</div></div>
