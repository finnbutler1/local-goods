{{-- One step of the counter page, worked out by App\Support\CounterStage from the saved pay code. --}}
@php
    use App\Support\CounterStage;
    use App\Support\MerchantFee;
    use App\Support\Money;
    use App\Support\PaymentStatus;
    $payCode = $stage->payCode;
    $figures = MerchantFee::showsFiguresTo(auth()->user());
    $fee = MerchantFee::current();
@endphp
<div data-stage="{{ $stage->name }}" class="space-y-4">
@if ($stage->name === CounterStage::REVIEW)
    <h2 tabindex="-1" data-stage-heading class="text-2xl font-extrabold tracking-tight">Check the amount</h2>
    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1" data-pay-review>
        <dt class="text-muted">Amount</dt><dd class="money text-4xl text-ink">{{ Money::format($payCode->amount_cents) }}</dd>
        @if ($for = $payCode->itemsSummary())
            <dt class="text-muted">Items</dt><dd class="text-ink" data-items>{{ $for }}</dd>
        @endif
        <dt class="text-muted">Customer</dt><dd class="tabular font-semibold text-ink">{{ $payCode->employee->initials() }}</dd>
        <dt class="text-muted">Code expires</dt><dd class="text-ink">{{ $payCode->expires_at->setTimezone('America/New_York')->format('g:i A') }}</dd>
    </dl>
    @include('partials.tax-breakdown', ['tax' => $payCode->taxBreakdown(), 'class' => 'rounded-xl bg-band p-3 text-sm text-ink'])
    @if ($figures)
        @include('partials.merchant-fee', ['sale' => $payCode->amount_cents, 'fee' => $fee->centsOn($payCode->amount_cents), 'class' => 'grid grid-cols-[1fr_auto] gap-x-3 rounded-xl bg-band p-3 text-sm text-ink'])
    @endif
    <p role="alert" data-stage-message hidden class="text-lg font-bold text-hold"></p>
    <form method="POST" action="{{ route('merchant.pay-code.confirm', $payCode) }}" data-busy="{{ PaymentStatus::CHECKING_SHOP }}" data-counter-confirm>
        @csrf
        <input type="hidden" name="counter" value="1">
        <input type="hidden" name="fee_change" value="{{ $fee->changeId }}">
        <x-button type="submit" variant="accent" size="lg" class="w-full">Confirm payment</x-button>
    </form>
    <div class="grid grid-cols-2 gap-2">
        <form method="POST" action="{{ route('merchant.pay-code.decline', $payCode) }}" data-busy="Declining…">
            @csrf
            <input type="hidden" name="counter" value="1">
            <x-button type="submit" variant="secondary" class="w-full">Decline</x-button>
        </form>
        <form method="POST" action="{{ route('merchant.pay-code.clear') }}" data-busy="Clearing…">
            @csrf
            <input type="hidden" name="counter" value="1">
            <x-button type="submit" variant="ghost" class="w-full">Different code</x-button>
        </form>
    </div>
@elseif ($stage->name === CounterStage::CHECKING)
    <h2 tabindex="-1" data-stage-heading class="text-2xl font-extrabold tracking-tight">Checking</h2>
    <p class="money text-4xl text-ink">{{ Money::format($payCode->amount_cents) }}</p>
    <p class="text-lg font-semibold text-ink">{{ $payCode->employee->initials() }}</p>
    <p role="status" data-stage-message class="text-lg font-bold text-hold">{{ PaymentStatus::CHECKING_SHOP }}</p>
    <noscript><p class="text-sm">Refresh this page to see the result.</p></noscript>
@elseif ($stage->name === CounterStage::RESULT)
    <h2 tabindex="-1" data-stage-heading class="sr-only">{{ PaymentStatus::of($stage->payment)->heading() }}</h2>
    @include('merchant.partials.pay-result', ['payment' => $stage->payment])
    <form method="POST" action="{{ route('merchant.pay-code.clear') }}" data-busy="One moment…">
        @csrf
        <input type="hidden" name="counter" value="1">
        <x-button type="submit" size="lg" class="w-full">Next customer</x-button>
    </form>
    @if ($stage->payment->mayBeCancelledBy(auth()->user()))
        {{-- Asks "are you sure?" on a page of its own. --}}
        <form method="POST" data-busy="One moment…" data-counter-leaves action="{{ route('merchant.redemption.cancel', $stage->payment) }}">
            @csrf
            <input type="hidden" name="counter" value="1">
            <x-button type="submit" variant="secondary" class="w-full">Cancel this payment</x-button>
        </form>
    @endif
@else
    <h2 tabindex="-1" data-stage-heading class="text-2xl font-extrabold tracking-tight">Take a payment</h2>
    @if ($stage->merchant->left_at !== null || $stage->merchant->suspended_at !== null)
        <p data-no-payments>{{ $stage->merchant->left_at !== null ? 'Your shop is closed on Local Goods, so it can\'t take payments.' : 'Your shop can\'t take payments while it is suspended.' }}</p>
    @elsecan('take-payments')
        <p role="alert" data-stage-message @if ($stage->message === null) hidden @endif class="font-semibold text-hold">{{ $stage->message }}</p>
        <div data-scan hidden class="space-y-3">
            <x-button type="button" variant="accent" size="lg" class="w-full" data-scan-start>Scan code</x-button>
            <p class="text-sm text-muted" data-scan-hint>Point the camera at the code on the customer's phone. The camera turns off after a scan or a minute. No picture is kept or sent.</p>
            <div data-scan-view hidden class="space-y-3">
                <video data-scan-video muted playsinline aria-label="Camera view" class="aspect-square w-full rounded-xl bg-night object-cover"></video>
                <x-button type="button" variant="secondary" class="w-full" data-scan-stop>Stop camera</x-button>
            </div>
        </div>
        @include('sandbox.use-my-code', ['merchant' => $stage->merchant, 'counter' => true])
        <form method="POST" action="{{ route('merchant.pay-code.lookup') }}" data-busy="Checking the code…" class="space-y-3" data-counter-typed>
            @csrf
            <input type="hidden" name="counter" value="1">
            <x-error-summary :fields="['pay_code' => ['Pay code', 'pay_code']]" />
            @include('dashboards.partials.pay-code-field', ['disabled' => false])
            <x-button type="submit" variant="secondary" size="lg" class="w-full">Check code</x-button>
        </form>
    @else
        <x-button type="button" size="lg" class="w-full" disabled aria-describedby="counter-read-only">Scan code</x-button>
        @include('dashboards.partials.pay-code-field', ['disabled' => true])
        <p id="counter-read-only" class="text-sm text-muted">Read-only: judges can't take payments. The shop scans or types the customer's code, checks the amount, and presses Confirm payment.</p>
    @endif
@endif
</div>
