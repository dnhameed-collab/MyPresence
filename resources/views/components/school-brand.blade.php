@props(['sub' => '', 'school' => null, 'card' => false]){{-- card: layar masuk (nama sekolah sudah ditulis di bawahnya) --}}
@php
    // Logo sekolah (Profil Sekolah) menggantikan logo MyPresence; tanpa logo sekolah tetap logo MyPresence.
    $brandSchool = $school ?: app(\App\Tenancy\TenantContext::class)->get();
    $brandLogo = $brandSchool ? app(\App\Tenancy\TenantFiles::class)->url($brandSchool->logo_path, 120) : null;
@endphp
@if ($brandLogo)
<div class="brand"><span class="brand-logo school"><img src="{{ $brandLogo }}" alt="Logo {{ $brandSchool->name }}" width="512" height="512"></span><div class="brand-copy">@unless ($card)<strong>{{ $brandSchool->name }}</strong>@endunless<small><span class="by">My<b>Presence</b>@if ($sub) · {{ $sub }}@endif</span></small></div></div>
@else
<div class="brand"><span class="brand-logo"><img src="{{ asset('img/logo-vertical.svg') }}" alt="ParamaEdu.Tech" width="584" height="308"></span><div class="brand-copy"><strong>My<span>Presence</span></strong>@if ($sub)<small>{{ $sub }}</small>@endif</div></div>
@endif
