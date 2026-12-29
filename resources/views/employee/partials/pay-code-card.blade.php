{{--
    The pay code screen (ADR 0026). Big enough to read across a counter at 375px. Screen readers get the
    code one character at a time and a fixed expiry time; the ticking countdown is hidden from them, and a
    polite live region speaks only at one minute left and when it expires. Polls for the merchant's answer (resources/js/pay-code.js);
    only the server says a code expired, because the shop may confirm in its last second.
--}}
@php use App\Support\Money; $expires = $expiresAt->setTimezone('America/New_York'); @endphp
<div @class(['print-hide mt-5 rounded-2xl border-2 p-5 text-center sm:p-6', 'border-primary bg-primary-tint' => ! $sample, 'border-dashed border-edge bg-page' => $sample])
     @if ($statusUrl) data-pay-code data-pay-code-status-url="{{ $statusUrl }}" data-pay-code-result-url="{{ $resultUrl }}" @endif
     data-expires-at="{{ $expiresAt->toIso8601String() }}">
    <p class="font-semibold text-ink">Show this code to the cashier at {{ $merchantName }}</p>
    {{-- For the shop's Scan code button (ADR 0059): dark on white in both themes, or a camera can't read it. --}}
    @php $qr = \App\Support\PayCodeQr::of($sample ? 'SAMPLE' : $code); @endphp
    <svg viewBox="0 0 {{ $qr->size }} {{ $qr->size }}" role="img" aria-label="QR code for the cashier to scan. It holds the same code as below." shape-rendering="crispEdges" data-pay-code-qr
         class="pay-code-qr mx-auto mt-3 block w-full max-w-60 rounded-xl"><path d="{{ $qr->path }}"/></svg>
    <p class="mx-auto mt-2 max-w-xs text-sm text-ink" data-qr-help>Show this to the cashier. They scan it from their Local Goods Counter page.</p>
    <p class="mt-3 whitespace-nowrap font-display text-[clamp(2rem,12.5vw,4rem)] font-bold leading-none tracking-[0.12em] text-ink" aria-hidden="true">{{ $code }}</p>
    <p class="sr-only">{{ $sample ? 'Sample pay code' : 'Pay code' }}: {{ $spoken }}</p>
    <p class="money mt-4 text-3xl text-ink">{{ Money::format($amountCents) }}</p>
    @if ($items) <p class="mt-1 text-ink" data-items>{{ $items }}</p> @endif
    @include('partials.tax-breakdown', ['tax' => $tax, 'class' => 'mx-auto mt-3 max-w-xs text-left text-sm text-ink'])
    <p class="mt-3 text-sm text-ink">
        <span aria-hidden="true">Expires in <span class="tabular font-semibold" data-countdown>{{ $sample ? '10:00' : sprintf('%d:%02d', intdiv($left = max(0, (int) now()->diffInSeconds($expiresAt, false)), 60), $left % 60) }}</span> · at {{ $expires->format('g:i A') }}</span>
        <span class="sr-only">Expires at {{ $expires->format('g:i A') }}</span>
    </p>
    <p class="sr-only" aria-live="polite" data-countdown-announce></p>

    @if ($sample)
        <p class="mt-3 text-sm text-muted">Sample only: judges can't get pay codes. The cashier scans or types the code on their Counter page.</p>
    @else
        <p class="mt-3 flex items-center justify-center gap-2 text-sm text-ink" role="status">
            <svg viewBox="0 0 24 24" fill="none" class="size-4 motion-safe:animate-spin" aria-hidden="true" data-pay-code-spinner><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
            <span data-pay-code-waiting>Waiting for {{ $merchantName }} to confirm…</span>
        </p>
        <noscript><p class="mt-2 text-sm text-muted">Refresh this page to see when it's confirmed.</p></noscript>
        <form method="POST" action="{{ $cancelUrl }}" data-busy="Cancelling…" class="mt-4">
            @csrf
            <x-button type="submit" variant="secondary" class="w-full bg-surface">Cancel</x-button>
        </form>
    @endif
</div>
