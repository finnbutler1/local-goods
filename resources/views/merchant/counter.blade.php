<x-app-shell title="Counter" active="counter" :context="collect([$merchant->name, $merchant->district?->name])->filter()->implode(' · ')">
{{-- One customer after another without a reload (ADR 0059): resources/js/counter.js swaps the stage below.
     Without JavaScript the same forms work as ordinary pages, with the code typed. --}}
<div class="mx-auto max-w-xl space-y-5" data-counter data-counter-now="{{ route('merchant.counter.now') }}">
    <header>
        <x-station-sign as="p">{{ $merchant->name }}</x-station-sign>
        <h1 class="page-title">Counter</h1>
    </header>
    @if (\App\Services\Sandbox\Sandbox::active())
        @include('sandbox.merchant-picker')
    @endif

    @include('partials.decided-now', ['url' => route('merchant.dashboard').'#decided-heading'])
    <p class="sr-only" role="status" data-counter-say></p>
    <section aria-label="Take a payment" class="counter-panel p-5 sm:p-6" data-counter-stage>
        @include('merchant.partials.counter-stage', ['stage' => $stage])
    </section>

    <p><a href="{{ route('merchant.dashboard') }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Sales and payouts</a></p>
</div>
</x-app-shell>
