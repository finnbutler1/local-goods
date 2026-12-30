{{-- A receipt for one paid purchase (ADR 0061). Prints on one page, in black and white too. Not a tax invoice. --}}
@php
    use App\Support\Money;
    $day = fn ($at) => $at?->copy()->setTimezone('America/New_York')->format('F j, Y') ?? '';
@endphp
<x-app-shell title="Receipt" active="billing" :context="$employer->name">
<div class="mx-auto mb-8 max-w-2xl space-y-4 print-hide">
    <h1 class="page-title">Receipt</h1>
    <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
        <x-button data-print>Print or save as PDF</x-button>
        <a href="{{ route($employer->organizationKind()->page('employer.billing')) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to Billing</a>
    </div>
</div>

<article class="report mx-auto max-w-2xl space-y-6" aria-labelledby="receipt-title" data-receipt>
    <header>
        <x-logo class="print-only mb-2" />
        <h2 id="receipt-title" class="report-title text-2xl font-bold tracking-tight text-ink">Receipt {{ $purchase->reference }}</h2>
        <p class="mt-3 inline-block border border-frame px-2 py-1 font-semibold text-ink" data-test-mode>Test mode: no real money was charged.</p>
    </header>
    <dl class="grid gap-x-6 gap-y-2 sm:grid-cols-[10rem_1fr]">
        <dt class="font-semibold">Paid by</dt><dd>{{ $employer->name }}</dd>
        <dt class="font-semibold">Paid to</dt><dd>Local Goods (a prototype)</dd>
        <dt class="font-semibold">Date paid</dt><dd>{{ $day($purchase->paid_at ?? $purchase->purchased_at) }}</dd>
        <dt class="font-semibold">How</dt><dd>{{ $purchase->isStripe() ? 'Card, in Stripe test mode' : 'Simulated: no card was used' }}</dd>
    </dl>
    <table data-rtable="fit" class="w-full text-left">
        <caption class="sr-only">What was paid</caption>
        <thead><tr><th scope="col">For</th><th scope="col" class="text-right">Amount</th></tr></thead>
        <tbody>
            @foreach ($receipt['lines'] as $line)
                <tr class="border-b border-line"><td class="py-2 pr-4">{{ $line['label'] }}</td><td class="tabular py-2 text-right">{{ Money::format($line['cents']) }}</td></tr>
            @endforeach
            <tr class="border-b border-frame font-bold"><td class="py-2 pr-4">Total paid</td><td class="tabular py-2 text-right" data-receipt-total>{{ Money::format($receipt['total']) }}</td></tr>
            @foreach ($receipt['refunds'] as $refund)
                <tr class="border-b border-line"><td class="py-2 pr-4">{{ $refund['label'] }}{{ $refund['at'] ? ', '.$day($refund['at']) : '' }}</td><td class="tabular py-2 text-right">{{ Money::format(-$refund['cents']) }}</td></tr>
            @endforeach
            @if ($receipt['refunds'] !== [])
                <tr class="font-bold"><td class="py-2 pr-4">Total paid, less what went back</td><td class="tabular py-2 text-right" data-receipt-net>{{ Money::format($receipt['net']) }}</td></tr>
            @endif
        </tbody>
    </table>
    <p class="text-sm">This is a receipt for a test. It is not a tax invoice, and not tax advice. It shows the purchase as it stands on {{ $day(now()) }}.</p>
</article>
</x-app-shell>
