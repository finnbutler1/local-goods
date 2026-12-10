{{-- The first line of every printout (Cmd+P), hidden on screen (.print-only).
     The date is made here, in Washington time, so it needs no JavaScript. The
     second part is the honesty line: it stands in for the sidebar's "Demo mode"
     note, the sandbox bar and the money-mode badges, which are hidden on paper,
     so a printout never looks like real money. --}}
@php
    $sandbox = \App\Services\Sandbox\Sandbox::active();
    $money = \App\Support\StripeMode::active() ? 'Stripe test mode, no real money' : 'Simulated payments, no real money';
    if ($sandbox) {
        $money = \App\Services\Sandbox\SandboxStripe::available() ? 'Sandbox, Stripe test account, no real money' : 'Sandbox, nothing is real';
    }
@endphp
<p class="print-only print-header" data-print-header>
    Local Goods · uselocalgoods.com · Printed {{ now('America/New_York')->format('F j, Y') }}
    <br>Demo: fictional data · {{ $money }}
</p>
