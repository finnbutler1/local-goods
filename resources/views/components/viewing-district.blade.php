{{-- ADR 0047 steps 2 and 7: the platform admin has no district of their own, so a page
     about one district says which one it shows and offers the others as plain links
     (?district=<slug>, remembered for the session by RememberPlatformDistrict; works
     without JS). Nothing for anyone else: a BID admin sees their own district, judges
     the demo one, and ?district= does nothing for them. --}}
@php $current = app(\App\Support\CurrentOrganization::class); @endphp
@if ($current->viewingAsPlatform())
    @php
        $shown = $current->pageDistrict();
        $districts = \App\Models\District::orderBy('name')->orderBy('id')->get();
    @endphp
    <p class="mt-2 text-sm font-semibold text-muted" data-viewing-district>Viewing: {{ $shown->bid?->name ?? $shown->name }} ({{ $shown->is_demo ? 'demo' : 'real' }})</p>
    @if ($districts->count() > 1)
        <nav aria-label="Choose a district" class="print-hide mt-2" data-district-picker>
            <p class="text-sm text-muted">Show another district:</p>
            <ul class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                @foreach ($districts as $d)
                    <li>
                        <a href="{{ request()->url() }}?district={{ urlencode($d->slug) }}" @if ($d->is($shown)) aria-current="page" @endif
                           class="tap-target font-semibold text-primary underline-offset-4 hover:underline aria-[current=page]:text-ink aria-[current=page]:underline">{{ $d->bid?->name ?? $d->name }}{{ $d->is_demo ? ' (demo)' : '' }}</a>
                    </li>
                @endforeach
            </ul>
        </nav>
    @endif
@endif
