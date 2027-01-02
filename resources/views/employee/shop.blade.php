{{-- One shop's page (ADR 0066): what it is, where it is, and both ways to pay. Who looks at it is never recorded. --}}
@php use App\Support\PayPage; @endphp
<x-app-shell :title="$shop->name" active="explore" :balance="$balance"
             :context="collect([$employee->employer->name, $employee->employer->district?->name])->filter()->implode(' · ')">
<p class="pb-3"><a href="{{ route('explore') }}" data-back-to-explore class="tap-target font-semibold text-primary underline underline-offset-4">‹ Explore</a></p>
<header class="pb-6">
    <x-station-sign as="p">{{ $shop->groupLabel() }}</x-station-sign>
    <h1 class="page-title break-words">{{ $shop->name }}</h1>
    <p class="mt-2">{{ $shop->address }}</p>
    @if ($fictional)
        <p class="mt-1 text-sm text-muted" data-no-directions>Fictional shop, so no directions.</p>
    @elseif (filled($shop->address))
        {{-- Google learns the address asked for, never which of our pages the link was on. --}}
        <p class="mt-1"><a href="{{ 'https://www.google.com/maps/dir/?'.http_build_query(['api' => 1, 'destination' => $shop->address.(str_contains($shop->address, 'Washington') ? '' : ', Washington, DC')]) }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" data-directions
            class="tap-target font-semibold text-primary underline underline-offset-4">Directions in Google Maps<span class="sr-only"> (opens a new tab)</span></a></p>
    @endif
</header>
<div class="max-w-3xl space-y-6" data-shop-page>
    @include('partials.decided-now', ['url' => route('wallet').'#decided-heading'])
    <div id="wallet-tabs" class="scroll-mt-24" data-tabs>
        @include('employee.partials.pay-tabs', ['tabUrl' => fn ($key) => route('shops.show', ['merchant' => $shop->id, 'pay' => $key])])
        <div role="tabpanel" id="panel-to-go" aria-labelledby="tab-to-go" tabindex="0" class="mt-6" @if ($way !== PayPage::TO_GO) hidden @endif>
            @include('employee.partials.order-to-go')
        </div>
        <div role="tabpanel" id="panel-in-person" aria-labelledby="tab-in-person" tabindex="0" class="mt-6" @if ($way !== PayPage::IN_PERSON) hidden @endif>
            @include('employee.partials.pay-in-person', ['payResult' => null])
        </div>
    </div>
</div>
@if ($building)
    <div class="mt-10">@include('building.partials.ai-notice')</div>
@endif
</x-app-shell>
