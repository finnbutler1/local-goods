{{-- Pay in person (ADR 0026): the amount or menu items at $shop, then a one-time code for the cashier. On Pay no shop is known yet ($shop = null): pick one. --}}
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
        @include('employee.partials.live-code')
    @else
        @if ($payResult?->isBeingChecked() && ! $payResult->isUnfinished())
            {{-- The shop pressed Confirm and the answer isn't saved yet. Asks until it is, then shows the payment (resources/js/pay-code.js). --}}
            <div class="ledger-note mt-4" data-pay-code data-pay-code-checking data-pay-code-status-url="{{ route('employee.pay-code.status', $payResult) }}" data-pay-code-result-url="{{ route('pay', ['pay_code' => $payResult->id]) }}">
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

        @if ($shop === null)
            <x-error-summary :bag="\App\Http\Controllers\Employee\PayCodeController::ERRORS" :fields="['pay_merchant_id' => ['Where you are paying', 'pay-merchant']]" />
            @include('employee.partials.shop-links', ['id' => 'pay-merchant', 'heading' => 'Where are you paying?', 'to' => \App\Support\PayPage::IN_PERSON, 'error' => $payErrors->first('pay_merchant_id')])
        @else
            {{-- How much. The code is for exactly this amount, at this merchant only. --}}
            <form method="POST" action="{{ route('employee.pay-code.store') }}" data-busy="Getting your pay code…" data-basket class="mt-5 space-y-5">
                @csrf
                <x-request-key action="pay-code" />
                <x-error-summary :bag="\App\Http\Controllers\Employee\PayCodeController::ERRORS" :others="true" :fields="['items' => ['Menu', 'pay-items'], 'amount' => ['Amount', 'pay-amount']]" />
                <input type="hidden" name="pay_merchant_id" value="{{ $shop->id }}">
                <p class="text-lg font-semibold">Paying {{ $shop->name }}</p>

                @include('employee.partials.basket-fields', [
                    'prefix' => 'pay-',
                    'menu' => $menu,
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
