@php
    use App\Support\Money;
    // Why a payment waited is only for the people who decide, never a judge (ADR 0059).
    $showsWhy = Gate::allows('see-payment-limits');
@endphp

<x-app-shell title="Fraud Review" active="fraud-review"
             :context="$bid ? $bid->name.' BID · '.$bid->city : $district->name">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">{{ $bid ? $bid->name.' BID · '.$bid->city : $district->name }}</x-station-sign>
        <h1 class="page-title">Fraud Review</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">Redemption Fraud Detection</p>
        <p class="page-lede">
            Every new redemption is scored by AI from anonymous signals (no names) before any merchant is paid.
            Larger payments, or several close together that add up, wait for a person even when the AI cleared them.
            The AI can be wrong, so a waiting redemption is never approved or denied automatically: a person at the BID or Local Goods decides.
            If the AI check fails for any reason, the redemption is held, never cleared.
        </p>
        @can('see-payment-limits')
            @php $limits = \App\Support\PaymentLimits::current(); @endphp
            <p class="mt-4 max-w-[52rem] text-sm text-muted" data-payment-limits>
                <span class="font-semibold text-ink">Automatic limit:</span>
                {{ $limits ? 'one payment over '.Money::format($limits->paymentCents).', or over '.Money::format($limits->dailyCents).' for one employee in 24 hours, waits for a person even if the AI cleared it.' : 'none is set, so every payment waits for a person.' }}
            </p>
        @endcan
        <p class="mt-4 flex max-w-[52rem] flex-wrap items-center gap-2 text-sm text-muted">
            <x-money-mode />
            {{ \App\Support\StripeMode::active()
                ? 'Held redemptions never reach Stripe. Approving one funded by Stripe-paid credits sends its one Stripe test-mode transfer to the merchant; denying sends nothing, ever.'
                : (\App\Support\StripeMode::blocked() ? 'Payments aren\'t available right now: approving a redemption records what the merchant is owed, and it is paid later. Denying sends nothing, ever.'
                : 'Stripe isn\'t connected on this server: approving a redemption records what the merchant is owed, and payouts are simulated.') }}
        </p>
    </header>

    @include('partials.waiting-for-a-person')

    <div aria-live="polite">
        @if ($example)
            <div class="border-t-[3px] {{ $example->isUnderReview() ? 'border-hold bg-hold-bg text-hold' : 'border-ok bg-ok-bg text-ok' }} px-4 py-4 sm:px-5" tabindex="-1" data-flash data-collusion-example="{{ $example->id }}">
                <p class="font-semibold">
                    Collusion example: {{ Money::format($example->amount_cents) }} at {{ $example->merchant->name }} by {{ $example->employee->publicLabel() }} (synthetic).
                    The real AI {{ $example->scored_by === 'fallback' ? 'check failed, so it was held automatically' : ($example->ai_decision === 'hold' ? 'held it' : 'cleared it') }}.
                </p>
                <p class="mt-1 text-sm">
                    @if ($example->isUnderReview() && $example->ai_decision !== 'hold')
                        An honest miss: the AI judged this one ordinary, and only the automatic dollar limit stopped it. No money moves until a person approves it below.
                    @elseif ($example->isUnderReview())
                        No money moves until a person approves it below.
                    @else
                        An honest miss: the AI judged this one ordinary, so the gate let it through like any cleared redemption.
                    @endif
                    <a href="{{ $exampleUrl }}" class="font-semibold underline underline-offset-4">See it below</a>
                </p>
            </div>
        @endif
    </div>

    {{-- Every undecided payment, however old: never cut off, only paged (WaitingForAPerson::payments). --}}
    <section aria-labelledby="waiting-payments-heading" data-waiting-payments="{{ $waiting->total() }}">
        <h2 id="waiting-payments-heading" class="stop-subtitle scroll-mt-24 text-2xl">Payments waiting for a person</h2>
        @if ($waiting->isEmpty())
            <p class="mt-3 text-muted">None. Every payment has been decided.</p>
        @else
            <p class="mt-2 text-sm text-muted">{{ $waiting->total() }} in all, the longest wait first.@if ($waiting->hasPages()) Showing {{ $waiting->firstItem() }} to {{ $waiting->lastItem() }}.@endif</p>
            <ul class="entry-list mt-4">
                @foreach ($waiting as $redemption)
                    @include('bid-admin.partials.redemption-row')
                @endforeach
            </ul>
            @if ($waiting->hasPages())
                <nav aria-label="Pages of waiting payments" class="print-hide mt-6 flex flex-wrap items-center gap-2">
                    @foreach ($waiting->getUrlRange(1, $waiting->lastPage()) as $number => $url)
                        @if ($number === $waiting->currentPage())
                            <span aria-current="page" class="grid min-h-11 place-items-center border-2 border-ink px-3 font-bold">Page {{ $number }}</span>
                        @else
                            <a href="{{ $url }}" class="grid min-h-11 place-items-center px-3 font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4">Page {{ $number }}</a>
                        @endif
                    @endforeach
                </nav>
            @endif
        @endif
    </section>

    <div class="grid-12 gap-y-8">
        <dl class="col-span-12 grid grid-cols-2 gap-x-6 lg:col-span-5">
            <div class="rule-top">
                <dt class="figure-label">AI-scored redemptions</dt>
                <dd class="money mt-2 text-5xl">{{ $scoredCount }}</dd>
            </div>
            <div class="rule-top border-hold">
                <dt class="figure-label text-hold">Under review</dt>
                <dd class="money mt-2 text-5xl text-hold">{{ $waiting->total() }}</dd>
            </div>
        </dl>

        <div class="col-span-12 flex flex-wrap items-start gap-x-8 gap-y-6 lg:col-span-7 lg:justify-end lg:pt-4">
        @if (\App\Services\Fraud\CollusionExample::availableIn($district) && Gate::allows('run-collusion-example'))
            <form method="POST" action="{{ route('bid-admin.collusion-example') }}" data-busy="Asking the AI… this can take a few seconds">
                @csrf
                <x-request-key action="collusion-example" />
                <x-button type="submit" variant="accent" aria-describedby="example-help">Run a collusion example</x-button>
                <p id="example-help" class="mt-1.5 max-w-xs text-sm text-muted">A fresh synthetic redemption at Farragut Grind with a credit-to-cash pattern, checked by the real AI. One AI call.</p>
            </form>
        @endif
        @can('reset-demo')
            @php $resetDemo = \App\Support\Confirmations::resetDemo(); @endphp
            <form method="POST" action="{{ route('bid-admin.reset') }}" data-busy="Resetting the demo…" id="{{ $resetDemo->formId() }}">
                @csrf
                <x-button type="submit" variant="secondary" aria-describedby="reset-help" data-confirm="{{ $resetDemo->dialogId() }}">Reset demo</x-button>
                <p id="reset-help" class="mt-1.5 text-sm text-muted">Restores the seeded demo data only.</p>
            </form>
            <x-confirm :confirmation="$resetDemo" />
        @endcan
        </div>
    </div>

    <section aria-labelledby="recent-heading">
        <h2 id="recent-heading" class="stop-subtitle text-2xl">Recent redemptions</h2>
        <p class="mt-2 text-sm text-muted">The newest {{ \App\Http\Controllers\BidAdmin\BidAdminController::RECENT }} that aren't waiting for a person. Waiting ones are in the list above.</p>
        @if ($recent->isEmpty())
            <div class="ledger-note mt-4 border-dashed px-6 py-10">
                <p class="font-semibold">No redemptions yet.</p>
                <p class="mt-1 max-w-md text-muted">When an employee spends credits, the redemption shows here with Redemption Fraud Detection's score, and any that need a person wait at the top of this page for a decision.</p>
            </div>
        @else
        <ul class="entry-list mt-4">
            @foreach ($recent as $redemption)
                @include('bid-admin.partials.redemption-row')
            @endforeach
        </ul>
        @endif
    </section>
</div>
</x-app-shell>
