{{-- ADR 0047 step 2: the platform admin has no district of their own, so a
     page about one district says which one it shows. Nothing for anyone else
     (a BID admin sees their own district; judges the demo one). A district
     picker for the platform admin comes later (ADR 0047 step 7). --}}
@php $current = app(\App\Support\CurrentOrganization::class); @endphp
@if ($current->viewingDemoAsPlatform())
    <p class="mt-2 text-sm font-semibold text-muted" data-viewing-district>Viewing: {{ $current->bid()?->name ?? $current->pageDistrict()->name }} (demo)</p>
@endif
