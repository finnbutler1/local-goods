{{-- Explore (ADR 0066): where credits can be spent. The search and the kinds run in the browser (resources/js/explore.js)
     and are never sent; without JavaScript the kinds are links and the whole list is here. --}}
@php
    use App\Support\MerchantGroups; use App\Support\PayPage; use App\Support\PlacesToSpend;
    $district = $employee->employer->district;
    $mapStops = $shops->filter(fn ($m) => $m->latitude !== null && $m->longitude !== null)->map(fn ($m) => [
        'name' => $m->name, 'lat' => (float) $m->latitude, 'lng' => (float) $m->longitude, 'href' => route('shops.show', $m),
    ])->values()->all();
@endphp
<x-app-shell title="Explore" active="explore" :balance="$balance"
             :context="collect([$employee->employer->name, $employee->employer->district?->name])->filter()->implode(' · ')">
{{-- Shops come first (ADR 0066 addendum): on a phone the search, the kinds and the first shop show without scrolling (explore.spec.mjs). --}}
<header class="pb-3 max-sm:-mt-2">
    <div class="flex items-center justify-between gap-4">
        <h1 class="page-title mt-0">Explore</h1>
        <a href="{{ route('faq') }}" class="tap-target text-sm font-semibold text-primary underline underline-offset-4">Questions?</a>
    </div>
    <p class="text-[0.9375rem] leading-snug text-muted lg:mt-2">Independent shops and services in the {{ $district?->name ?? 'district' }}.@if ($employee->employer->is_demo || \App\Services\Sandbox\Sandbox::active()) All are fictional in this demo.@endif</p>
    @if ($employee->hasOptedOutOfCredits() && ! $employee->hasLeft())
        <p class="mt-2 text-muted" data-opted-out-notice>You have stopped receiving credits. The credits here are still yours to spend. <a href="{{ route('employee.credits') }}" class="font-semibold text-primary underline">Receiving credits</a></p>
    @endif
</header>
<div class="explore-desk max-w-3xl space-y-3" data-explore
     data-old-links="{{ json_encode(['history' => route('wallet').'#history', 'recent-heading' => route('wallet').'#recent-heading', 'decided-heading' => route('wallet').'#decided-heading', 'waiting-heading' => route('wallet').'#waiting-heading', 'pay' => route('pay').'#pay', 'redeem' => route('pay', ['tab' => PayPage::TO_GO]).'#redeem', 'wallet-tabs' => route('pay')]) }}"
     data-shop-link="{{ route('shops.show', 0) }}">
    <div class="explore-now space-y-3 empty:hidden">
        @include('employee.partials.notices')
        @include('partials.decided-now', ['url' => route('wallet').'#decided-heading'])
        @if ($liveCode)
            <section aria-label="Your pay code">@include('employee.partials.live-code')</section>
        @endif
        @if ($waiting || $decided)
            <nav aria-label="Payments that waited for a person" data-payments-in-short class="max-w-md rounded-xl border-2 border-frame bg-surface px-3 text-[0.9375rem] font-semibold">
                @if ($waiting) <a href="{{ route('wallet') }}#waiting-heading" data-waiting-in-short class="flex min-h-11 items-center text-primary underline underline-offset-4">{{ $waiting }}</a> @endif
                @if ($decided) <a href="{{ route('wallet') }}#decided-heading" data-decided-in-short class="flex min-h-11 items-center text-primary underline underline-offset-4">{{ $decided }}</a> @endif
            </nav>
        @endif
        @include('employee.partials.no-credits')
    </div>

    <div class="explore-find">
        <div role="search" hidden data-shop-search-box>
            <label for="shop-search" class="block font-semibold">Search shops</label>
            <input id="shop-search" type="search" autocomplete="off" placeholder="Name, kind or street" aria-describedby="shop-search-hint" data-shop-search
                   class="mt-1.5 block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2.5 focus-visible:border-primary">
            <p id="shop-search-hint" class="mt-1 text-sm text-muted">Searches happen on your device. We never see them.</p>
        </div>
        <ul class="mt-2 flex flex-wrap gap-2" aria-label="Filter by kind of business">
            @foreach (collect(['' => 'All'])->merge($groups) as $value => $label)
                <li><a href="{{ route('explore', array_filter(['group' => $value])) }}#browse" data-group="{{ $value }}" @if ($group === (string) $value) aria-current="true" @endif
                       class="tap-target inline-flex items-center rounded-full border-2 border-frame px-4 py-1.5 text-[0.9375rem] font-bold text-ink hover:bg-band aria-[current=true]:bg-ink aria-[current=true]:text-page">{{ $label }}</a></li>
            @endforeach
        </ul>
    </div>

    {{-- One row that slides sideways on a phone; a column beside the list on a wide screen. --}}
    @if ((! $liveCode && $payAgain->isNotEmpty()) || $newToYou->isNotEmpty())
    <div class="explore-side relative flex gap-6 overflow-x-auto" role="region" tabindex="0" aria-label="Pay again, and new to you" data-suggestions @if ($group !== '') hidden @endif>
        @unless ($liveCode) @include('employee.partials.pay-again', ['short' => true]) @endunless
        @if ($newToYou->isNotEmpty())
            <nav aria-labelledby="new-heading" data-new-to-you>
                <h2 id="new-heading" class="text-sm font-semibold whitespace-nowrap">New to you</h2>
                <ul class="mt-1 flex gap-2">
                    @foreach ($newToYou as $place)
                        <li><x-button :href="route('shops.show', $place)" variant="secondary" size="sm" class="bg-surface whitespace-nowrap">{{ $place->name }}</x-button></li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </div>
    @endif

    <section id="browse" aria-labelledby="browse-heading" class="explore-list scroll-mt-24">
        <h2 id="browse-heading" class="sr-only">Where you can spend</h2>
        {{-- The count sits on the left of the Map button's row; the map opens under both, above the list. --}}
        <div class="relative">
            <p role="status" data-shop-count class="absolute inset-y-auto left-0 flex min-h-11 w-[calc(100%-6rem)] items-center leading-snug font-semibold">{{ $shown }} {{ str('place')->plural($shown) }}{{ $group !== '' ? ' in '.MerchantGroups::label($group) : '' }}</p>
            @if ($mapStops !== [])
                <details class="explore-map" data-explore-map>
                    <summary class="relative ml-auto flex min-h-11 w-fit cursor-pointer items-center rounded-full border-2 border-frame bg-surface px-5 py-0! text-[0.9375rem] font-bold text-ink hover:bg-band">Map</summary>
                    <x-district-diagram id="wallet-map" class="mt-3" :stops="$mapStops" local="" :district="$district"
                        :title="'Map of the '.($district?->shortName() ?? 'local').' district. Each stop is a shop in the list below, and opens its page.'" />
                </details>
            @else
                <div class="min-h-11"></div>
            @endif
        </div>
        <p class="text-sm text-muted" data-shop-order>{{ PlacesToSpend::ORDER }}</p>
        <p data-no-shops @if ($shown > 0) hidden @endif class="ledger-note mt-4 border-dashed text-muted">No shops here match. <a href="{{ route('explore') }}#browse" data-show-all class="tap-target font-semibold text-primary underline underline-offset-4">Show all shops</a></p>
        <ul class="merchant-line mt-1">
            @foreach ($shops as $place)
                @php $kind = MerchantGroups::groupOf((string) $place->category); @endphp
                <li id="merchant-{{ $place->id }}" tabindex="-1" data-shop="{{ $kind }}" data-words="{{ mb_strtolower($place->name.' '.$place->category.' '.$place->groupLabel().' '.$place->address) }}" @if ($group !== '' && $group !== $kind) hidden @endif
                    class="card-link scroll-mt-24 focus:outline-none focus-visible:ring-[3px] focus-visible:ring-focus">
                    <h3><a href="{{ route('shops.show', $place) }}" class="tap-target text-[1.0625rem] font-extrabold text-primary underline decoration-2 underline-offset-4 hover:decoration-accent stretched-link">{{ $place->name }}</a></h3>
                    <p class="text-sm text-muted"><span data-merchant-group>{{ $place->groupLabel() }}</span>@if (filled($place->address)) · {{ $place->address }}@endif</p>
                </li>
            @endforeach
        </ul>
    </section>

    @include('employee.partials.personal-email')
</div>
@if ($building)
    <div class="mt-10">@include('building.partials.ai-notice')</div>
@endif
</x-app-shell>
