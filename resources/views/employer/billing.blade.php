{{-- Billing (ADR 0061): what the employer paid, what went back, and every purchase. Totals from the ledger. --}}
@php
    use App\Services\Reports\EmployerBilling;
    use App\Support\Money;
    $day = fn ($at) => $at?->copy()->setTimezone('America/New_York')->format('M j, Y') ?? '—';
    // Without its fees a total would be wrong, so a judge sees no total of a purchase that has one.
    $sums = ! $readOnly || $totals['fees'] === 0;
    $link = 'tap-target font-semibold text-primary underline underline-offset-4';
@endphp
<x-app-shell title="Billing" active="billing" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">{{ $employer->organizationKind()->label() }} · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Billing</h1>
        <p class="page-lede">Everything {{ $readOnly ? 'this '.strtolower($employer->organizationKind()->label()) : 'you' }} paid Local Goods, everything that went back, and a receipt for each paid purchase.</p>
        <p class="mt-2 font-semibold" data-test-mode>Test mode: no real money was charged.</p>
        <p class="mt-1 text-muted">Nothing renews by itself. You pay only when you buy credits.</p>
    </header>

    <section aria-labelledby="totals-heading" class="space-y-4">
        <h2 id="totals-heading" class="text-2xl font-semibold text-primary">So far</h2>
        <x-card class="max-w-xl">
            <dl class="space-y-2" data-billing-totals>
                <div class="flex justify-between gap-4"><dt>Credits bought</dt><dd class="tabular">{{ Money::format($totals['credits']) }}</dd></div>
                @unless ($readOnly)
                    <div class="flex justify-between gap-4"><dt>Fees</dt><dd class="tabular">{{ $totals['fees'] === 0 ? 'None' : Money::format($totals['fees']) }}</dd></div>
                @endunless
                @if ($sums)
                    <div class="flex justify-between gap-4 border-t border-line pt-2 font-semibold"><dt>Paid</dt><dd class="tabular">{{ Money::format($totals['paid']) }}</dd></div>
                @endif
                <div class="flex justify-between gap-4"><dt>Went back to you</dt><dd class="tabular">{{ Money::format(-$totals['back']) }}</dd></div>
                @if ($totals['on_its_way'] !== 0)
                    <div class="flex justify-between gap-4"><dt>Refund on its way</dt><dd class="tabular">{{ Money::format(-$totals['on_its_way']) }}</dd></div>
                @endif
                @if ($sums)
                    <div class="flex justify-between gap-4 border-t border-line pt-2 text-lg font-bold"><dt>Paid, less what went back</dt><dd class="money tabular">{{ Money::format($totals['net']) }}</dd></div>
                @endif
            </dl>
        </x-card>
        <p class="max-w-3xl text-sm text-muted">Only paid purchases count here. A pending or cancelled one is listed below but nothing was paid for it.</p>
    </section>

    <section aria-labelledby="purchases-heading" class="space-y-4">
        <h2 id="purchases-heading" class="text-2xl font-semibold text-primary">Purchases</h2>
        @if ($purchases->isEmpty())
            <p class="ledger-note border-dashed text-muted">No purchases yet. <a href="{{ route('employer.dashboard') }}#buy" class="font-semibold text-primary underline underline-offset-4">Buy credits</a></p>
        @else
            <x-rtable label="Purchases" sticky>
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Purchases, newest first</caption>
                    <thead><tr><th scope="col">Purchase</th><th scope="col">Credits</th>@unless ($readOnly)<th scope="col">Fees</th><th scope="col">Total</th>@endunless<th scope="col">Went back</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Receipt</span></th></tr></thead>
                    <tbody>
                        @foreach ($purchases as $purchase)
                            @php
                                $paid = in_array($purchase->status, $purchase::PAID_STATUSES, true);
                                $one = EmployerBilling::of($purchase);
                            @endphp
                            <tr data-billing-row="{{ $purchase->status }}">
                                <td data-primary>{{ $day($purchase->purchased_at) }} <span class="block text-sm font-normal text-muted">{{ $purchase->reference }}</span></td>
                                <td data-label="Credits" class="tabular">{{ Money::format($purchase->amount_cents) }}</td>
                                @unless ($readOnly)
                                    <td data-label="Fees" class="tabular">{{ $purchase->feeCents() === 0 ? 'None' : Money::format($purchase->feeCents()) }}</td>
                                    <td data-label="Total" class="tabular">{{ Money::format($purchase->totalCents()) }}</td>
                                @endunless
                                <td data-label="Went back" class="tabular">{{ $paid ? Money::format($one['back']) : '—' }}</td>
                                <td data-label="Status">
                                    @if ($purchase->isCancelled())
                                        <x-badge tone="neutral">Cancelled: nothing paid</x-badge>
                                    @elseif ($purchase->isPending())
                                        <x-badge tone="hold">Pending: not paid yet</x-badge>
                                    @else
                                        <x-badge tone="ok">{{ $purchase->isStripe() ? 'Paid (Stripe test mode)' : 'Paid (simulated)' }}</x-badge>
                                    @endif
                                    @foreach ($one['stories'] as $part)
                                        <div class="mt-2"><x-badge :tone="$part['tone']" wrap>{{ $part['label'] }}</x-badge><p class="mt-1 text-sm">{{ $part['sentence'] }}</p></div>
                                    @endforeach
                                </td>
                                <td data-label="">
                                    @if ($paid && (! $readOnly || $purchase->feeCents() === 0))
                                        <a href="{{ route($employer->organizationKind()->page('employer.billing.receipt'), $purchase) }}" class="{{ $link }}">Receipt<span class="sr-only"> for {{ $purchase->reference }}</span></a>
                                    @elseif ($purchase->isPending() && ! $readOnly)
                                        <a href="{{ route('employer.dashboard') }}#purchases-heading" class="{{ $link }}">Pay or cancel<span class="sr-only"> {{ $purchase->reference }}</span></a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            {{ $purchases->links() }}
        @endif
    </section>

    @if ($requests->isNotEmpty())
        <section aria-labelledby="requests-heading" class="space-y-4">
            <h2 id="requests-heading" class="text-2xl font-semibold text-primary">Refunds you asked for</h2>
            <x-rtable label="Refunds you asked for">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Refunds of unspent credits you asked for</caption>
                    <thead><tr><th scope="col">Asked</th><th scope="col">Amount</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($requests as $request)
                            <tr>
                                <td data-primary>{{ $day($request->created_at) }}</td>
                                <td data-label="Amount" class="tabular">{{ $request->amountLabel() }}</td>
                                <td data-label="Status">{{ $request->statusLabel() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        </section>
    @endif

    <p><a href="{{ route('employer.dashboard') }}#refund-credits" class="{{ $link }}">Ask for a refund of unspent credits</a></p>
</div>
</x-app-shell>
