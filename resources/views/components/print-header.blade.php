@props(['notice' => true])
{{-- The first line of every printout (Cmd+P), hidden on screen (.print-only).
     The date is made here, in Washington time, so it needs no JavaScript. The
     second part is the honesty line: it stands in for the sidebar's "Demo mode"
     note, the sandbox bar and the money-mode badges, which are hidden on paper,
     so a printout never looks like real money. It follows the world like the
     on-screen labels: "Demo: fictional data" only where that is true. --}}
@php
    $sandbox = \App\Services\Sandbox\Sandbox::active();
    $money = match (\App\Support\StripeMode::current()) {
        \App\Support\StripeMode::STRIPE => 'Stripe test mode, no real money',
        \App\Support\StripeMode::BLOCKED => 'Payments paused, no real money',
        default => 'Simulated payments, no real money',
    };
    if ($sandbox) {
        $money = \App\Services\Sandbox\SandboxStripe::available() ? 'Sandbox, Stripe test account, no real money' : 'Sandbox, nothing is real';
    }
    // The world decides the first half (ADR 0047 step 8): "fictional" only where it is true.
    $world = \App\Support\HonestyLabels::demoFor(auth()->user()) ? 'Demo: fictional data' : \App\Support\HonestyLabels::REAL_TITLE;
@endphp
<p class="print-only print-header" data-print-header>
    Local Goods · uselocalgoods.com · Printed {{ now('America/New_York')->format('F j, Y') }}
    @if ($notice)
        <br>{{ $world }} · {{ $money }}
    @endif
</p>
