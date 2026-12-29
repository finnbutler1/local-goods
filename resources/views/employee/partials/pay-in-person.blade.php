{{-- Pay in person (ADR 0026): pick a merchant, the amount or menu items, then get a one-time code for the cashier. --}}
@php use App\Models\PayCode; use App\Support\Money; use App\Support\SalesTax; @endphp
<x-card as="section" id="pay" aria-labelledby="pay-heading" class="scroll-mt-24">
    <x-station-sign heading-id="pay-heading" class="-mx-5 -mt-5 mb-4 rounded-none rounded-t-[4px] sm:-mx-6 sm:-mt-6 sm:mb-5">Pay in person</x-station-sign>
    {{-- With a code on screen, the code comes first: no scrolling at the counter (ADR 0059). --}}
    @unless ($liveCode)
    <p class="mt-2 text-[0.9375rem]">At the counter: get a pay code, the cashier scans or types it and confirms. Nothing is charged until they do.</p>
    <p class="mt-2 text-[0.9375rem]" data-larger-payments>Larger payments, or several close together that add up, wait for a person at the BID or Local Goods to check them, so they may not finish at the counter. Your credits are set aside meanwhile.</p>
    @endunless

    <div class="pay-body">

    @if ($liveCode)
        <p class="print-only">Your pay code is not printed. Open the page on your phone to show it.</p>
        @include('employee.partials.pay-code-card', [
            'code' => $liveCode->displayCode(),
            'spoken' => $liveCode->spokenCode(),
            'merchantName' => $liveCode->merchant->name,
            'amountCents' => $liveCode->amount_cents,
            'items' => $liveCode->itemsSummary(),
            'tax' => $liveCode->taxBreakdown(),
            'expiresAt' => $liveCode->expires_at,
            'statusUrl' => route('employee.pay-code.status', $liveCode),
            'resultUrl' => route('employee.wallet', ['pay_code' => $liveCode->id]).'#wallet-tabs',
            'cancelUrl' => route('employee.pay-code.cancel', $liveCode),
            'sample' => false,
        ])
    @else
        @if ($payResult?->isBeingChecked() && ! $payResult->isUnfinished())
            {{-- The shop pressed Confirm and the answer isn't saved yet. Asks until it is, then shows the payment (resources/js/pay-code.js). --}}
            <div class="ledger-note mt-4" data-pay-code data-pay-code-checking data-pay-code-status-url="{{ route('employee.pay-code.status', $payResult) }}" data-pay-code-result-url="{{ route('employee.wallet', ['pay_code' => $payResult->id]) }}#wallet-tabs">
                <p class="font-semibold">{{ $payResult->merchant->name }} pressed Confirm.</p>
                <p class="mt-1" role="status" data-pay-code-waiting>Checking your payment. This can take a few seconds.</p>
                <noscript><p class="mt-2 text-sm">Refresh this page to see the result.</p></noscript>
            </div>
        @elseif ($payResult && ! $payResult->redemption)
            @php
                $outcome = match (true) {
                    $payResult->currentStatus() === PayCode::STATUS_EXPIRED => 'That pay code expired before it was used.',
                    $payResult->cancelled_by === PayCode::BY_MERCHANT => $payResult->merchant->name.' declined that pay code.',
                    $payResult->cancelled_by === PayCode::BY_SHOP_STOPPED => $payResult->merchant->name.' isn\'t taking Local Goods credits, so your pay code was cancelled. Your credits are still yours.',
                    $payResult->cancelled_by === PayCode::BY_BALANCE => 'There weren\'t enough credits for that payment.',
                    $payResult->isUnfinished() => 'The check on that payment didn\'t finish.',
                    default => 'That pay code was cancelled.',
                };
            @endphp
            <p class="ledger-note mt-4" data-pay-outcome>
                {{ $outcome }} Nothing was charged.{{ $payResult->isUnfinished() ? ' Get a new code to try again.' : '' }}
            </p>
        @endif

        @if ($payMerchant === null)
            {{-- Step 1: where you're paying. --}}
            <form method="GET" action="{{ route('employee.wallet') }}#pay" class="mt-5 space-y-4">
                <x-error-summary :bag="\App\Http\Controllers\Employee\PayCodeController::ERRORS" :fields="['pay_merchant_id' => ['Where you are paying', 'pay-merchant']]" />
                <input type="hidden" name="tab" value="in-person">
                <div>
                    <label for="pay-merchant" class="block font-semibold">Where are you paying?</label>
                    <select id="pay-merchant" name="pay_merchant" required
                            class="mt-1.5 block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 text-ink focus-visible:border-primary"
                            @if ($payErrors->has('pay_merchant_id')) aria-invalid="true" aria-describedby="pay-merchant-error" @endif>
                        <option value="">Choose a merchant</option>
                        @foreach ($merchants as $merchant)
                            <option value="{{ $merchant->id }}">{{ $merchant->name }} ({{ $merchant->groupLabel() }})</option>
                        @endforeach
                    </select>
                    @if ($payErrors->has('pay_merchant_id')) <p id="pay-merchant-error" class="mt-1.5 text-sm font-semibold text-hold">{{ $payErrors->first('pay_merchant_id') }}</p> @endif
                </div>
                <x-button type="submit" size="lg" class="w-full">Next</x-button>
            </form>
        @else
            {{-- Step 2: how much. The code is for exactly this amount, at this merchant only. --}}
            <form method="POST" action="{{ route('employee.pay-code.store') }}" data-busy="Getting your pay code…" data-basket class="mt-5 space-y-5">
                @csrf
                <x-request-key action="pay-code" />
                <x-error-summary :bag="\App\Http\Controllers\Employee\PayCodeController::ERRORS" :others="true" :fields="['items' => ['Menu', 'pay-items'], 'amount' => ['Amount', 'pay-amount']]" />
                <input type="hidden" name="pay_merchant_id" value="{{ $payMerchant->id }}">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <p class="text-lg font-semibold">Paying {{ $payMerchant->name }}</p>
                    <a href="{{ route('employee.wallet', ['tab' => 'in-person']) }}#pay" class="tap-target text-sm font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Change merchant</a>
                </div>

                @include('employee.partials.basket-fields', [
                    'prefix' => 'pay-',
                    'menu' => $payMenu,
                    'quantities' => old('pay_merchant_id') ? old('items', []) : [],
                    'amount' => old('pay_merchant_id') ? old('amount') : null,
                    'errors' => $payErrors,
                ])

                @can('redeem')
                    <x-button type="submit" variant="accent" size="lg" class="w-full">Get pay code</x-button>
                @else
                    <x-button type="submit" variant="accent" size="lg" class="w-full" disabled aria-describedby="pay-read-only-note">Get pay code</x-button>
                    <p id="pay-read-only-note" class="text-sm text-muted">Read-only: judges can't get pay codes.</p>
                @endcan
            </form>
        @endif

        @cannot('redeem')
            {{-- Judges: what the code screen looks like. Not a real code; nothing is stored. --}}
            <div class="mt-6">
                @php $sampleTax = SalesTax::forItems([['name' => 'Paperback', 'unit_price_cents' => 1800, 'quantity' => 1, 'tax_category' => 'general']]); @endphp
                <p class="entry-label">Sample code screen</p>
                @include('employee.partials.pay-code-card', [
                    'code' => 'K7M 4PQ',
                    'spoken' => 'K, 7, M, 4, P, Q',
                    'merchantName' => 'Page & Quill Books',
                    'amountCents' => $sampleTax->totalCents,
                    'items' => '1× Paperback',
                    'tax' => $sampleTax,
                    'expiresAt' => now()->addMinutes(PayCode::EXPIRES_MINUTES),
                    'statusUrl' => null,
                    'resultUrl' => null,
                    'cancelUrl' => null,
                    'sample' => true,
                ])
            </div>
        @endcannot
    @endif
    </div>
</x-card>
