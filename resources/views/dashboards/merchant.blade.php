@php use App\Support\Money; use App\Support\SalesTax; $figures = \App\Support\MerchantFee::showsFiguresTo(auth()->user()); @endphp

<x-app-shell title="Merchant dashboard" active="dashboard"
             :context="collect([$merchant?->name ?? 'Merchant', $merchant?->district?->name])->filter()->implode(' · ')">
@if ($merchant === null)
    <section aria-labelledby="empty-heading" class="ledger-note border-dashed px-6 py-12">
        <h1 id="empty-heading" class="text-2xl font-extrabold tracking-tight">No business is linked to this login yet</h1>
        <p class="mt-2 max-w-md text-muted">Once the BID adds your business to Local Goods, your sales and payouts appear here. Ask the BID team if you expected to see them.</p>
    </section>
@else
<div class="admin-desk space-y-12">
    @if ($joining)
        <div class="max-w-3xl space-y-3" data-joining>
            @include('apply.partials.prototype-notice')
            <p class="ledger-note">
                <span class="font-semibold">Not live yet.</span> The BID approved {{ $merchant->name }}. Employees can spend credits here
                once Stripe confirms your payouts account below and Local Goods has checked your shop.
            </p>
        </div>
    @endif
    @if ($merchant->confirmation_needed_at !== null)
        <div class="max-w-3xl">@include('partials.shop-being-checked', ['shop' => $merchant])</div>
    @endif
    @include('partials.shop-stopped', ['shop' => $merchant])
    @if (\App\Services\Sandbox\Sandbox::active())
        @include('sandbox.merchant-picker')
    @endif
    {{-- New sales pop up as a toast on every merchant page (resources/js/sale-alert.js); this sets the optional sound for all of them. --}}
    <label class="sale-alert-sound min-h-11 items-center gap-2 text-sm text-muted">
        <input type="checkbox" data-sale-alert-sound class="size-5"> Play a short sound for new sales
    </label>
    <header>
        <x-station-sign as="p">Merchant dashboard · {{ $merchant->name }}</x-station-sign>
        <h1 class="page-title">Your Local Goods sales</h1>
        <p class="page-lede">
            <a href="{{ route('faq') }}" class="font-semibold text-primary underline underline-offset-4">Questions?</a> Customers from employers in the BID pay with Local Goods credits. You're owed a redemption once it clears.
            @if ($stripe)
                Redemptions paid for with Stripe-paid credits are sent to your Stripe account (test mode) as they clear; older, simulated history stays simulated.
            @elseif ($paymentsBlocked)
                Payouts are paused right now. Everything you sell is recorded as owed to you and paid later.
            @else
                Stripe isn't connected on this server, so payouts are simulated: recorded in the ledger, no money moves.
            @endif
        </p>
        <p class="mt-4"><a href="{{ route('merchant.menu') }}" class="font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">See and change your menu</a> ({{ $merchant->products()->count() }} {{ Str::plural('product', $merchant->products()->count()) }})</p>
        @unless (\App\Services\Sandbox\Sandbox::active())
            <p class="mt-2"><a href="{{ route('merchant.details') }}" class="font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Your shop's name and address</a></p>
        @endunless
        <x-money-mode class="mt-3" />
    </header>

    {{-- Pay in person (ADR 0026): the customer shows a pay code, the cashier types it here and confirms. --}}
    <section id="take-payment" aria-labelledby="take-payment-heading" class="print-hide counter-panel scroll-mt-24">
        <div class="counter-panel-head">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-6 shrink-0" aria-hidden="true"><rect x="7" y="3" width="10" height="18" rx="2"/><path d="M10 7h4M10 12h4M10 16h4"/></svg>
            <h2 id="take-payment-heading" class="text-2xl font-extrabold tracking-tight">Take a payment</h2>
        </div>
        <div class="grid gap-6 p-5 sm:p-6 xl:grid-flow-dense xl:grid-cols-12 xl:gap-x-6">
        @if ($payResult)
            @php $paidOk = $payResult->isApproved(); @endphp
            <div @class(['rounded-2xl border-2 p-4 xl:col-span-12', 'border-ok bg-ok-bg text-ok' => $paidOk, 'border-hold bg-hold-bg text-hold' => ! $paidOk]) data-pay-result>
                <p class="font-display text-2xl font-semibold">{{ $paidOk ? 'Payment confirmed' : 'Payment not completed yet' }}</p>
                <p class="tabular mt-1 text-lg font-semibold text-ink">{{ Money::format($payResult->amount_cents) }} · {{ $payResult->employee->initials() }}</p>
                @if ($for = $payResult->itemsSummary()) <p class="text-ink" data-items>{{ $for }}</p> @endif
                @include('partials.tax-breakdown', ['tax' => $payResult->taxBreakdown(), 'compact' => true, 'class' => 'text-sm text-ink'])
                <p class="mt-2 text-ink">
                    @if ($paidOk)
                        Cleared. You're owed it on Local Goods; hand over the order.
                    @elseif ($payResult->isUnderReview())
                        @if ($why = $payResult->plainWaitingReason()) {{ $why }} You aren't owed it until it's approved. @else It's being held for a quick review, and no money moves until the BID or Local Goods decides. @endif
                        If they pay another way, press Cancel this payment; otherwise wait for the review.
                    @else
                        Cancelled: the credits went back to the customer. You aren't owed it.
                    @endif
                </p>
                @unless ($paidOk) <p class="mt-2"><x-status-badge :redemption="$payResult" /></p> @endunless
            </div>
        @endif

        @if ($heldAtCounter->isNotEmpty())
            {{-- Held in-person payments: if the customer paid another way, cancel so the hold can never be approved later. --}}
            <div class="xl:col-span-5 xl:col-start-8">
                <h3 class="text-lg font-bold tracking-tight text-ink">Held at the counter</h3>
                <p class="text-sm text-muted">Not completed yet: no money moves until the BID or Local Goods decides. If the customer paid another way, cancel it here.</p>
                <ul class="ruled-rows mt-3">
                    @foreach ($heldAtCounter as $held)
                        <li id="held-{{ $held->id }}" class="flex flex-wrap items-center justify-between gap-3 scroll-mt-24">
                            <div class="min-w-0">
                                <p class="font-semibold"><span class="ledger-num">{{ Money::format($held->amount_cents) }}</span> · {{ $held->employee->initials() }}</p>
                                @if ($for = $held->itemsSummary()) <p class="text-sm break-words" data-items>{{ $for }}</p> @endif
                                @include('partials.tax-breakdown', ['tax' => $held->taxBreakdown(), 'compact' => true, 'class' => 'text-sm text-muted'])
                                <p class="text-sm text-muted">{{ $held->created_at->setTimezone('America/New_York')->format('M j, g:i A') }} · <x-badge tone="hold">Under review</x-badge></p>
                            </div>
                            @if ($held->mayBeCancelledBy(auth()->user()))
                                @php $cancelHeld = \App\Support\Confirmations::cancelHeldPayment($held); @endphp
                                <form method="POST" action="{{ route('merchant.redemption.cancel', $held) }}" data-busy="Cancelling the payment…" id="{{ $cancelHeld->formId() }}">
                                    @csrf
                                    <x-button type="submit" variant="secondary" size="sm" aria-label="Cancel this payment: {{ Money::format($held->amount_cents) }} from {{ $held->employee->initials() }}" data-confirm="{{ $cancelHeld->dialogId() }}">Cancel this payment</x-button>
                                </form>
                                <x-confirm :confirmation="$cancelHeld" />
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($lookedUp)
            {{-- Step 2: check it, then confirm. The customer is shown by initials only. --}}
            <div class="max-w-xl xl:col-span-6 xl:col-start-1" data-pay-review>
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                    <dt class="text-muted">Amount</dt><dd class="money text-4xl text-ink">{{ Money::format($lookedUp->amount_cents) }}</dd>
                    @if ($for = $lookedUp->itemsSummary())
                        <dt class="text-muted">Items</dt><dd class="text-ink" data-items>{{ $for }}</dd>
                    @endif
                    <dt class="text-muted">Customer</dt><dd class="tabular font-semibold text-ink">{{ $lookedUp->employee->initials() }}</dd>
                    <dt class="text-muted">Code expires</dt><dd class="text-ink">{{ $lookedUp->expires_at->setTimezone('America/New_York')->format('g:i A') }}</dd>
                </dl>
                @include('partials.tax-breakdown', ['tax' => $lookedUp->taxBreakdown(), 'class' => 'mt-3 max-w-xs rounded-xl bg-band p-3 text-sm text-ink'])
                @if ($figures)
                    @include('partials.merchant-fee', ['sale' => $lookedUp->amount_cents, 'fee' => $fee->centsOn($lookedUp->amount_cents), 'class' => 'mt-3 grid max-w-xs grid-cols-[1fr_auto] gap-x-3 rounded-xl bg-band p-3 text-sm text-ink'])
                @endif
                <div class="mt-4 grid gap-2 sm:grid-cols-2">
                    <form method="POST" action="{{ route('merchant.pay-code.confirm', $lookedUp) }}" data-busy="Checking with Redemption Fraud Detection…">
                        @csrf
                        <input type="hidden" name="fee_change" value="{{ $fee->changeId }}">
                        <x-button type="submit" variant="accent" size="lg" class="w-full">Confirm payment</x-button>
                    </form>
                    <form method="POST" action="{{ route('merchant.pay-code.decline', $lookedUp) }}" data-busy="Declining…">
                        @csrf
                        <x-button type="submit" variant="secondary" size="lg" class="w-full">Decline</x-button>
                    </form>
                </div>
                <form method="POST" action="{{ route('merchant.pay-code.clear') }}" data-busy="Clearing…" class="mt-2">
                    @csrf
                    <x-button type="submit" variant="ghost" size="sm">Enter a different code</x-button>
                </form>
            </div>
        @else
            {{-- Step 1: the customer's code. Judges get the same field, disabled and outside any form. --}}
            @if ($merchant->left_at !== null || $merchant->suspended_at !== null)
                <div class="max-w-xl space-y-3 xl:col-span-6 xl:col-start-1" data-no-payments>
                    @if ($errors->has('pay_code'))<p role="alert" class="font-semibold text-hold"><span aria-hidden="true">⚑</span> {{ $errors->first('pay_code') }}</p>@endif
                    <p>{{ $merchant->left_at !== null ? 'Your shop is closed on Local Goods, so it can\'t take payments.' : 'Your shop can\'t take payments while it is suspended.' }}</p>
                </div>
            @elsecan('take-payments')
                <form method="POST" action="{{ route('merchant.pay-code.lookup') }}" data-busy="Checking the code…" class="max-w-xl space-y-3 xl:col-span-6 xl:col-start-1">
                    @csrf
                    <x-error-summary :fields="['pay_code' => ['Pay code', 'pay_code']]" />
                    @include('dashboards.partials.pay-code-field', ['disabled' => false])
                    <x-button type="submit" size="lg" class="w-full">Check code</x-button>
                </form>
                @if ($errors->first('pay_code') === \App\Services\PayCodes::NOT_VALID)
                    @include('dashboards.partials.pay-code-not-valid-dialog')
                @endif
            @else
                <div class="max-w-xl space-y-3 xl:col-span-6 xl:col-start-1">
                    @include('dashboards.partials.pay-code-field', ['disabled' => true])
                    <x-button type="button" size="lg" class="w-full" disabled aria-describedby="take-payment-read-only">Check code</x-button>
                    <p id="take-payment-read-only" class="text-sm text-muted">Read-only: judges can't take payments.</p>
                </div>
            @endcan
            @cannot('take-payments')
                {{-- Judges: what the cashier sees after checking a code. A sample, not a real payment. --}}
                <div class="rounded-2xl border-2 border-dashed border-edge bg-page p-4 xl:col-span-5 xl:col-start-8">
                    <p class="entry-label">Sample, after a code is checked</p>
                    @php $sampleTax = SalesTax::forItems([['name' => 'Latte', 'unit_price_cents' => 575, 'quantity' => 2, 'tax_category' => 'prepared_food']]); @endphp
                    <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                        <dt class="text-muted">Amount</dt><dd class="money text-2xl text-ink">{{ Money::format($sampleTax->totalCents) }}</dd>
                        <dt class="text-muted">Items</dt><dd class="text-ink">2× Latte</dd>
                        <dt class="text-muted">Customer</dt><dd class="font-semibold text-ink">A.B.</dd>
                    </dl>
                    @include('partials.tax-breakdown', ['tax' => $sampleTax, 'class' => 'mt-3 max-w-xs rounded-xl bg-band p-3 text-sm text-ink'])
                    <p class="mt-2 text-sm text-muted">Then Confirm payment (checked by Redemption Fraud Detection, like every redemption) or Decline. A larger payment waits for a person at the BID or Local Goods, so it may not finish at the counter.</p>
                </div>
            @endcannot
        @endif
        </div>
    </section>

    <dl class="grid gap-x-6 gap-y-10 md:grid-cols-3">
        <div class="rule-heavy">
            <dt class="figure-label">Owed to you now</dt>
            <dd class="money mt-2 text-5xl">{{ Money::format($owedCents) }}</dd>
            <dd class="mt-1.5 text-sm text-muted">Cleared redemptions not yet paid out</dd>
            <dd class="mt-3 grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 border-t border-line pt-3 text-sm">
                <span>Owed via Stripe test mode</span><span class="ledger-num text-right font-semibold" data-owed="stripe">{{ Money::format($owedStripeCents) }}</span>
                <span>Owed, simulated</span><span class="ledger-num text-right font-semibold" data-owed="simulated">{{ Money::format($owedSimulatedCents) }}</span>
            </dd>
            <dd class="mt-3 text-sm text-muted" data-fee-now>Local Goods fee: {{ $figures ? $fee->label() : $fee->wordsLabel() }}</dd>
        </div>
        <div class="rule-heavy border-hold">
            <dt class="figure-label text-hold">Waiting for review, not owed yet</dt>
            <dd class="money mt-2 text-5xl text-hold">{{ Money::format($heldCents) }}</dd>
            <dd class="mt-1.5 text-sm text-hold">
                {{ $heldCount }} {{ Str::plural('redemption', $heldCount) }}. A person at the BID or Local Goods decides; only approved ones are owed. Larger payments always wait for that check.
            </dd>
        </div>
        <div class="rule-heavy">
            <dt class="figure-label">Cleared sales this month (including tax){{ $monthRefundedCents > 0 ? ', net of refunds' : '' }}</dt>
            <dd class="money mt-2 text-5xl" data-month-net>{{ Money::format($monthCents - $monthRefundedCents) }}</dd>
            @if ($monthRefundedCents > 0)
                {{-- Refunds (ADR 0028) count in the month they completed, like the BID impact figures. --}}
                <dd class="tabular mt-1.5 text-sm text-muted" data-month-refunds>Sales {{ Money::format($monthCents) }} · Refunds −{{ Money::format($monthRefundedCents) }} · Net {{ Money::format($monthCents - $monthRefundedCents) }}</dd>
            @endif
            <dd class="mt-1.5 text-sm text-muted">{{ $monthVisits }} cleared {{ Str::plural('visit', $monthVisits) }} · {{ Money::format($paidOutCents) }} paid out in all</dd>
        </div>
    </dl>

    {{-- DC sales tax on cleared menu orders (ADR 0027), for the merchant's records. Not tax advice; they file it. --}}
    <section id="tax" aria-labelledby="tax-heading" class="rule-top scroll-mt-24" data-tax-summary>
        <h2 id="tax-heading" class="stop-subtitle text-2xl">Tax collected</h2>
        <p class="mt-1.5 text-sm text-ink">For your records. Your business files and remits DC sales tax; Local Goods does not.</p>
        <dl class="mt-5 grid max-w-3xl gap-6 sm:grid-cols-2">
            @foreach (['this_month' => 'This month', 'last_month' => 'Last month'] as $key => $title)
                @php $month = $taxSummary[$key]; @endphp
                <div>
                    <dt class="figure-label">{{ $title }} ({{ $month['label'] }})</dt>
                    <dd class="money mt-1 text-3xl" data-tax-month="{{ $key }}">{{ Money::format($month['net_tax_cents']) }}</dd>
                    <dd class="text-sm text-muted">On {{ $month['orders'] }} cleared menu {{ Str::plural('order', $month['orders']) }}</dd>
                    @if ($month['refunds'] > 0)
                        {{-- Refunds (ADR 0028): their tax comes off in the month the refund completed. --}}
                        <dd class="tabular text-sm text-muted" data-tax-refunded="{{ $key }}">{{ Money::format($month['tax_cents']) }} added at checkout, less {{ Money::format($month['refunded_tax_cents']) }} refunded on {{ $month['refunds'] }} {{ Str::plural('refund', $month['refunds']) }}</dd>
                    @endif
                </div>
            @endforeach
        </dl>
        <details class="mt-5 max-w-3xl text-sm">
            <summary class="cursor-pointer font-semibold text-primary">How we count this</summary>
            <p class="mt-1 text-muted">
                The DC sales tax added at checkout to cleared menu orders, by the date of the order in DC time, at the rate snapshotted on each one.
                Held and denied orders aren't counted. Typed-in amounts already include any tax you charged and aren't split out here.
                When menu items are refunded, their tax (from the order's own snapshot) comes off in the month the refund completed.
                Rates are DC's published rates, shown for display; check them and your categories with your accountant.
            </p>
        </details>
        <p class="mt-3"><a href="{{ route('merchant.redemptions.csv') }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Download all redemptions (CSV, with subtotal, tax and total)</a></p>
    </section>

    <section id="received" aria-labelledby="received-heading" class="rule-top scroll-mt-24">
        <h2 id="received-heading" class="stop-subtitle text-2xl">Redemptions received</h2>
        <p class="mt-1.5 text-sm text-muted">
            Newest first. Customers are shown by initials only.
        </p>
        @if ($received->isEmpty())
            <p class="ledger-note mt-4 border-dashed text-muted">No Local Goods redemptions yet. They'll appear here as soon as a customer pays with credits.</p>
        @else
            <x-rtable sticky label="Redemptions received" class="mt-4">
                <table data-rtable="stack" class="w-full text-left text-sm">
                    <caption class="sr-only">Redemptions received</caption>
                    <thead>
                        <tr>
                            <th scope="col" class="py-2 pr-4">Customer</th>
                            <th scope="col" class="py-2 pr-4">When</th>
                            <th scope="col" class="py-2 pr-4">Order</th>
                            <th scope="col" class="py-2 pr-4">Status</th>
                            <th scope="col" class="py-2 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody id="received-rows">
                        @foreach ($received as $redemption)
                            <tr id="order-{{ $redemption->id }}" class="border-b border-line align-top scroll-mt-24" data-received-row @if ($loop->index >= \App\Support\ShowMore::RECEIVED) data-more @endif>
                                <th scope="row" data-primary class="py-3 pr-4 font-bold whitespace-nowrap">{{ $redemption->employee->initials() }} @if ($redemption->isGeneratedDemoActivity()) <x-demo-activity-badge /> @endif</th>
                                <td data-label="When" class="py-3 pr-4 whitespace-nowrap text-muted">{{ $redemption->created_at->setTimezone('America/New_York')->format('M j, g:i A') }} <span data-channel>· {{ $redemption->channelLabel() }}</span></td>
                                <td data-label="Order" class="stack-block min-w-64 py-3 pr-4">
                                    @if ($for = $redemption->itemsSummary())
                                        <p class="break-words" data-items>{{ $for }}</p>
                                    @endif
                                    @include('partials.tax-breakdown', ['tax' => $redemption->taxBreakdown(), 'compact' => true, 'class' => 'text-muted'])
                                    @if ($figures && $redemption->isApproved())
                                        @include('partials.merchant-fee', ['sale' => $redemption->amount_cents, 'fee' => (int) $redemption->merchant_fee_cents])
                                    @endif
                                    @if ($redemption->scored_by !== 'seed')
                                        <p class="text-muted" data-audit-trail>{{ implode(' → ', $redemption->merchantTrail()) }}</p>
                                    @endif
                                    @include('partials.correction-request', [
                                        'for' => 'redemption:'.$redemption->id, 'context' => \App\Support\CorrectionReasons::MERCHANT_REDEMPTION,
                                        'correction' => $redemption->latestCorrection, 'canAsk' => $redemption->mayAskForRefund(),
                                        'summary' => 'Customer was charged wrongly', 'action' => route('merchant.correction.redemption', $redemption), 'keyAction' => 'refund-sale',
                                    ])
                                </td>
                                <td data-label="Status" class="py-3 pr-4">
                                    @if ($redemption->isUnderReview())
                                        <x-badge tone="hold" :wrap="true" class="max-w-36">Waiting for review, not owed yet</x-badge>
                                    @elseif ($redemption->isCancelled())
                                        <x-badge tone="neutral">{{ $redemption->cancelledLabel() }}, not owed</x-badge>
                                    @elseif ($redemption->isRejected())
                                        <x-badge tone="neutral">Denied, not owed</x-badge>
                                    @else
                                        <x-badge tone="ok">Cleared</x-badge>
                                    @endif
                                </td>
                                <td data-label="Amount" @class(['tabular py-3 text-right text-base font-semibold whitespace-nowrap', 'text-muted line-through' => $redemption->isRejected()])>{{ Money::format($redemption->amount_cents) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            <x-show-more target="received-rows" :limit="\App\Support\ShowMore::RECEIVED" :loaded="$received->count()" noun="redemptions" />
        @endif
        @if (! $showAll && $receivedCount > $received->count())
            <p class="mt-3"><a href="{{ route('merchant.dashboard', ['all' => 1]) }}#received" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Show all {{ $receivedCount }} redemptions</a></p>
        @elseif ($showAll && $receivedCount > \App\Http\Controllers\Merchant\MerchantDashboardController::RECENT)
            <p class="mt-3"><a href="{{ route('merchant.dashboard') }}#received" class="font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Show the newest {{ \App\Http\Controllers\Merchant\MerchantDashboardController::RECENT }} only</a></p>
        @endif
    </section>

    <section aria-labelledby="payouts-heading" class="grid gap-y-12 xl:grid-cols-12 xl:gap-x-6">
        <div id="stripe" class="rule-top scroll-mt-24 xl:col-span-4">
            <h2 class="stop-subtitle text-2xl">Stripe account</h2>
            <div class="mt-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="font-semibold" data-onboarding="{{ $merchant->stripeOnboardingStatus() }}">{{ $merchant->stripeOnboardingLabel() }}</p>
                    <x-money-mode :mode="$merchant->stripe_account_id ? 'stripe' : null" :id="$merchant->stripe_account_id" />
                </div>
                <p class="mt-2 text-sm text-ink" data-fee-sentence>
                    @if ($fee->isNone())
                        Local Goods charges no fee on your sales right now.
                    @elseif ($figures)
                        Local Goods keeps a fee of {{ $fee->label() }}; Stripe transfers you the rest.
                    @else
                        Local Goods keeps a fee on each sale; Stripe transfers you the rest.
                    @endif
                </p>
                @if ($merchant->stripe_set_up_by_platform && $merchant->stripe_account_id)
                    <p class="mt-2 text-sm text-muted" data-platform-setup>
                        This fictional merchant's test account was set up by the Local Goods platform for the demo, with Stripe's test values.
                        Real merchants always onboard themselves through Stripe's Express pages.
                    </p>
                @endif
                @if ($paymentsBlocked)
                    <p class="mt-2 text-sm text-muted">Stripe isn't available right now. What you're owed is safe and waits here.</p>
                @elseif (! $stripe)
                    <p class="mt-2 text-sm text-muted">Stripe isn't connected on this server, so there is nothing to onboard yet.</p>
                @elseif ($merchant->isStripeOnboarded())
                    <p class="mt-2 text-sm text-muted">Stripe-funded cleared redemptions are transferred to this account as they clear.</p>
                @else
                    <p class="mt-2 text-sm text-muted">
                        Until onboarding is complete, money owed through Stripe ({{ Money::format($owedStripeCents) }}) waits here. Stripe asks for the
                        business details on its own page; in test mode use Stripe's test values.
                    </p>
                    @if ($canOnboard)
                        <div class="mt-4 flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('merchant.stripe.onboard') }}" data-busy="Opening Stripe…">
                                @csrf
                                <x-button type="submit" variant="accent">{{ $merchant->stripe_account_id ? 'Continue Stripe onboarding' : 'Start Stripe onboarding' }} (test mode)</x-button>
                            </form>
                            @if ($merchant->stripe_account_id)
                                <form method="POST" action="{{ route('merchant.stripe.sync') }}" data-busy="Checking with Stripe…">
                                    @csrf
                                    <x-button type="submit" size="sm">Check Stripe status</x-button>
                                </form>
                            @endif
                        </div>
                    @else
                        <p class="mt-3 text-sm text-muted">Read-only: judges can't onboard.</p>
                    @endif
                @endif
            </div>
        </div>

        <div id="payout-history" class="rule-top scroll-mt-24 xl:col-span-8">
            <h2 id="payouts-heading" class="stop-subtitle text-2xl">Payout history</h2>
            <p class="mt-1.5 text-sm text-muted">Each payout says how it was paid: a Stripe test-mode transfer from the Local Goods customer funds account (with its id), or simulated (recorded in the ledger, no money moved). Payouts are what you receive, after any Local Goods fee on each sale.</p>
            @if ($payouts->isEmpty())
                <p class="ledger-note mt-4 border-dashed text-muted">No payouts yet.</p>
            @else
                <x-rtable sticky label="Payout history" class="mt-4">
                    <table data-rtable="stack" class="w-full text-left text-sm">
                        <caption class="sr-only">Payout history</caption>
                        <thead>
                            <tr>
                                <th scope="col" class="py-2 pr-4">Paid</th>
                                <th scope="col" class="py-2 pr-4">How it was paid</th>
                                <th scope="col" class="py-2 text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody id="payout-rows">
                            @foreach ($payouts as $payout)
                                <tr class="border-b border-line align-top" @if ($loop->index >= \App\Support\ShowMore::PAYOUTS) data-more @endif>
                                    <th scope="row" data-primary class="py-3 pr-4 font-bold whitespace-nowrap">{{ $payout->paid_at?->setTimezone('America/New_York')->format('D, M j, Y') ?? 'Not paid yet' }}</th>
                                    <td data-label="How it was paid" class="stack-block min-w-64 py-3 pr-4">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            @if ($payout->isStripe())
                                                <x-badge :tone="match ($payout->status) { 'sent' => 'ok', 'failed', 'reversed' => 'hold', default => 'neutral' }">{{ match ($payout->status) {
                                                    'unfunded' => 'Owed, not paid yet', 'owed' => 'Owed, waiting for onboarding', 'pending' => 'Sending', 'sent' => 'Transferred',
                                                    'failed' => 'Not sent yet, still owed', 'reversed' => 'Reversed, owed again', default => ucfirst($payout->status) } }}</x-badge>
                                                <x-money-mode mode="stripe" :id="$payout->stripe_transfer_id" />
                                            @else
                                                <x-money-mode mode="simulated" />
                                            @endif
                                        </div>
                                        <p class="mt-1 text-muted" data-paid-from="{{ $payout->isStripe() ? 'customer-funds' : 'simulated' }}">
                                            @if (! $payout->isStripe())
                                                Simulated, from customer funds in the ledger; no money moved.
                                            @elseif ($payout->status === 'sent')
                                                Paid from the Local Goods customer funds account.
                                            @else
                                                To be paid from the Local Goods customer funds account.
                                            @endif
                                        </p>
                                        @if ($figures && $payout->redemption)
                                            @include('partials.merchant-fee', ['sale' => $payout->amount_cents + $payout->fee_cents, 'fee' => $payout->fee_cents])
                                        @endif
                                        @if ($payout->repayment)
                                            <p class="mt-1 text-muted" data-paid-again>Paid again after a reversal in Stripe, for redemption #{{ $payout->sale()?->id }}.</p>
                                        @endif
                                        @if ($payout->redemption)
                                            <p class="mt-1 text-muted" data-audit-trail>
                                                Redemption #{{ $payout->redemption->id }} ({{ $payout->redemption->employee->initials() }}): {{ implode(' → ', $payout->redemption->merchantTrail()) }}
                                            </p>
                                        @endif
                                        @if ($payout->status === 'sent' && $payout->wasReversedInStripe())
                                            <p class="mt-1 text-hold" data-part-reversed>{{ Money::format($payout->reversedCents()) }} of this was reversed in Stripe{{ \App\Services\Payments\PayAgain::owedCents($payout) > 0 ? ', so you are owed it again. A person decides what happens next.' : '. It is paid again as its own payout.' }}</p>
                                        @endif
                                        @if ($payout->failure_reason && $payout->status !== 'sent')
                                            <p class="mt-1 text-hold">{{ $payout->failure_reason }}</p>
                                        @endif
                                        @if ($payout->isStripe())
                                            @include('partials.correction-request', [
                                                'for' => 'payout:'.$payout->id, 'context' => \App\Support\CorrectionReasons::MERCHANT_PAYOUT,
                                                'correction' => $payout->latestCorrection, 'canAsk' => true,
                                                'summary' => 'I wasn\'t paid', 'action' => route('merchant.correction.payout', $payout), 'keyAction' => 'payout-question',
                                            ])
                                        @endif
                                    </td>
                                    <td data-label="Amount" class="tabular py-3 text-right text-base font-semibold whitespace-nowrap">{{ Money::format($payout->amount_cents) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-rtable>
                <x-show-more target="payout-rows" :limit="\App\Support\ShowMore::PAYOUTS" :loaded="$payouts->count()" noun="payouts"
                    :total="$showAllPayouts ? null : $payoutsCount" :reload="route('merchant.dashboard', ['all_payouts' => 1]).'#payout-history'" />
            @endif
        </div>
    </section>
</div>
@endif
</x-app-shell>
