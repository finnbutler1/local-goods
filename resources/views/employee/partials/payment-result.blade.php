@php use App\Support\Money; @endphp
{{-- Confirmation of the redemption just made, announced to screen readers. Show it at the counter. --}}
<div aria-live="polite">
    @if ($result)
        @php
            $status = \App\Support\PaymentStatus::of($result);
            $approved = $status->isApproved();
            $when = $result->created_at->setTimezone('America/New_York');
        @endphp
        <section aria-labelledby="confirmation-heading" tabindex="-1" data-flash @class([
            'rounded-3xl border-2 p-6 text-center sm:p-8',
            'border-ok bg-ok-bg text-ok' => $approved,
            'border-hold bg-hold-bg text-hold' => ! $approved,
        ])>
            {{-- A live clock and a gentle pulse show the merchant this is the live app, not a screenshot. --}}
            <span class="relative mx-auto grid size-16 place-items-center">
                @if ($approved)
                    <span class="absolute inset-0 rounded-full bg-ok opacity-30 motion-safe:animate-ping" aria-hidden="true"></span>
                @endif
                <span @class(['relative grid size-16 place-items-center rounded-full text-on-night', 'bg-ok' => $approved, 'bg-hold' => ! $approved]) aria-hidden="true">
                    @if ($approved)
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-9"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>
                    @else
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-9"><circle cx="12" cy="12" r="8.25"/><path d="M12 7.5V12l3 2"/></svg>
                    @endif
                </span>
            </span>
            <h2 id="confirmation-heading" class="mt-3 text-title font-extrabold tracking-[-0.035em]">{{ $status->heading() }}</h2>
            @if ($approved)
                <p class="mt-2 inline-flex items-center gap-2 rounded-full bg-surface px-3 py-1 text-sm font-semibold text-ink">
                    <span class="relative flex size-2.5" aria-hidden="true">
                        <span class="absolute inline-flex size-full rounded-full bg-ok opacity-60 motion-safe:animate-ping"></span>
                        <span class="relative inline-flex size-2.5 rounded-full bg-ok"></span>
                    </span>
                    Live · <span class="tabular" role="timer" aria-live="off" aria-label="Current time" data-live-clock>{{ now()->setTimezone('America/New_York')->format('g:i:s A') }}</span>
                </p>
            @endif
            <p class="tabular mt-2 font-display text-5xl font-semibold text-ink">{{ Money::format($result->amount_cents) }}</p>
            <p class="mt-1 text-lg font-semibold text-ink">{{ $result->merchant->name }}</p>
            @if ($for = $result->itemsSummary())
                <p class="mt-1 text-ink" data-items>{{ $for }}</p>
            @endif
            @include('partials.tax-breakdown', ['tax' => $result->taxBreakdown(), 'class' => 'mx-auto mt-3 max-w-xs text-left text-sm text-ink'])
            <dl class="mx-auto mt-4 grid max-w-xs grid-cols-2 gap-2 text-left text-sm text-ink">
                <dt class="text-muted">Confirmation</dt><dd class="tabular text-right font-semibold"><span class="whitespace-nowrap"><span id="confirmation-ref">{{ $result->reference() }}</span> <x-copy-button target="confirmation-ref" what="confirmation number" /></span></dd>
                <dt class="text-muted">Time</dt><dd class="text-right font-semibold">{{ $when->format('M j, g:i A') }}</dd>
                <dt class="text-muted">How</dt><dd class="text-right font-semibold" data-channel>{{ $result->channelLabel() }}</dd>
            </dl>
            @if ($result->isInPerson())
                <p class="mt-2"><x-badge>In person</x-badge></p>
            @endif
            <p class="mx-auto mt-4 max-w-sm font-semibold text-ink" data-charged>{{ $status->employeeCharged() }}</p>
            <p class="mx-auto mt-1 max-w-sm text-ink" data-next>{{ $status->employeeNext() }}</p>
            @if ($time = $status->reviewTime()) <p class="mx-auto mt-2 max-w-sm font-semibold text-ink" data-review-time>{{ $time }}</p> @endif
            <x-button :href="route('explore')" variant="secondary" class="mt-5 bg-surface">Done</x-button>
            @if (\App\Services\Sandbox\Sandbox::active())
                {{-- Sandbox only (ADR 0045 addendum): see this sale from the merchant's side. --}}
                <form method="POST" action="{{ route('sandbox.role') }}" data-busy="Switching…" data-see-as-merchant class="mt-3">
                    @csrf
                    <input type="hidden" name="role" value="merchant">
                    <input type="hidden" name="merchant_id" value="{{ $result->merchant_id }}">
                    <x-button type="submit" variant="secondary" class="bg-surface">See this as the merchant<span class="sr-only"> ({{ $result->merchant->name }})</span></x-button>
                </form>
            @endif
        </section>
    @endif
</div>
