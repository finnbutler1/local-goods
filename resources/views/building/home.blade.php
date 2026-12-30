{{-- A residential building's home (ADR 0062). What the building did itself is live; what residents
     spent is only the first sentence, which is the report's own figure under its privacy rules. --}}
@php
    use App\Enums\Occasion;
    use App\Support\Money;
    use Illuminate\Support\Str;
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $link = 'tap-target font-semibold text-primary underline underline-offset-4';
@endphp
<x-app-shell title="Building Home" active="dashboard" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-14">
    <header>
        <x-station-sign as="p">Building · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Building Home</h1>
        @if ($latestMonth)
            <p class="page-lede font-semibold" data-latest-month="{{ $latestMonth['shown'] ? 'shown' : 'hidden' }}">{{ $latestMonth['text'] }} <a href="{{ route('building.reports', ['period' => $latestMonth['period']->key]) }}" class="{{ $link }}">See the {{ $latestMonth['period']->start->format('F') }} report</a></p>
        @endif
        <p class="page-lede">Give residents credits to spend at independent {{ $employer->district ? $employer->district->shortName().' ' : 'local ' }}shops and services: a coffee, a haircut, a birthday card.</p>
        @if ($others !== [])
            <div class="mt-4 flex flex-wrap items-center gap-3" data-building-switcher>
                <span class="font-semibold">Your other {{ Str::plural('building', count($others)) }}:</span>
                @foreach ($others as $other)
                    <form method="POST" action="{{ route('choose.store') }}" data-busy="Switching…">
                        @csrf
                        <input type="hidden" name="membership_id" value="{{ $other['membership'] }}">
                        <x-button type="submit" variant="secondary" size="sm"><span class="sr-only">Switch to </span>{{ $other['name'] }}</x-button>
                    </form>
                @endforeach
                <a href="{{ route('building.all') }}" class="{{ $link }}">All buildings, side by side</a>
            </div>
        @endif
    </header>

    @include('employer.partials.terms')

    @if ($givingPaused)
        <p id="giving-paused-note" class="ledger-note text-sm" data-giving-paused><span class="font-semibold">Giving credits is paused.</span> {{ $givingPaused }}</p>
    @endif

    <section id="credits" aria-labelledby="credits-heading" class="scroll-mt-24 space-y-8">
        <h2 id="credits-heading" class="stop-subtitle text-2xl">Your credits</h2>
        <dl class="grid gap-x-6 gap-y-10 sm:grid-cols-3">
            <div class="rule-heavy">
                <dt class="figure-label">Bought</dt>
                <dd class="money mt-2 text-5xl" data-bought>{{ Money::format($bought) }}</dd>
                <dd class="mt-1.5 text-sm text-muted">Every paid purchase{{ $refunded > 0 ? ', before '.Money::format($refunded).' refunded to you' : '' }}</dd>
            </div>
            <div class="rule-heavy">
                <dt class="figure-label">Given to residents</dt>
                <dd class="money mt-2 text-5xl" data-given>{{ Money::format($given) }}</dd>
                <dd class="mt-1.5 text-sm text-muted">{{ $residents === 1 ? '1 resident lives' : $residents.' residents live' }} here now</dd>
            </div>
            <div class="rule-heavy">
                <dt class="figure-label">Left to give</dt>
                <dd class="money mt-2 text-5xl" data-ready>{{ Money::format($ready) }}</dd>
                <dd class="mt-1.5 text-sm text-muted">Paid for and not given yet</dd>
                @if ($returned->isNotEmpty())
                    <dd class="mt-3 border-t border-line pt-2 text-sm">{{ Money::format($returned->sum('cents')) }} came back from {{ Str::plural('payment', $returned->sum('count')) }} that {{ $returned->sum('count') === 1 ? 'wasn\'t' : 'weren\'t' }} approved. It shows with your spending updates, not on the day.</dd>
                @endif
            </div>
        </dl>
        <p class="flex flex-wrap gap-3">
            <x-button :href="route('building.give')" variant="accent">Give credits</x-button>
            <x-button :href="route('building.monthly')" variant="secondary">Repeat last month</x-button>
            <x-button :href="route('building.reports')" variant="secondary">See the report</x-button>
        </p>

        @if ($pending->isNotEmpty())
            <div id="purchases-heading" class="scroll-mt-24 space-y-3">
                <h3 class="text-xl font-bold tracking-tight">Not paid yet</h3>
                <ul class="divide-y divide-line border-y border-line">
                    @foreach ($pending as $purchase)
                        @php $cancel = \App\Support\Confirmations::cancelPurchase($purchase); @endphp
                        <li class="flex flex-wrap items-center justify-between gap-3 py-3" data-pending-purchase>
                            <span><strong class="tabular">{{ Money::format($purchase->totalCents()) }}</strong> <span class="text-muted">{{ $purchase->reference }}</span></span>
                            @unless ($readOnly || $paymentsBlocked)
                                <span class="flex flex-wrap gap-2">
                                    <form method="POST" action="{{ route('employer.purchases.pay', $purchase) }}" data-busy="Opening the payment…">
                                        @csrf
                                        <x-button type="submit" size="sm">Continue paying<span class="sr-only"> for {{ $purchase->reference }}</span></x-button>
                                    </form>
                                    <form method="POST" action="{{ route('employer.purchases.cancel', $purchase) }}" data-busy="Cancelling…" id="{{ $cancel->formId() }}">
                                        @csrf
                                        <x-button type="submit" size="sm" variant="secondary" data-confirm="{{ $cancel->dialogId() }}">Cancel<span class="sr-only"> {{ $purchase->reference }}</span></x-button>
                                    </form>
                                </span>
                                <x-confirm :confirmation="$cancel" />
                            @endunless
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-x-6 gap-y-12 xl:grid-cols-12">
            @include('employer.partials.buy-card')
            <section id="amounts" aria-labelledby="amounts-heading" class="scroll-mt-24 min-w-0 xl:col-span-7">
                <h3 id="amounts-heading" class="text-xl font-bold tracking-tight">What each occasion gives</h3>
                <p class="mt-1.5 text-muted">The same amount for everyone, so nobody is favored. Leave one empty to switch it off.</p>
                <form method="POST" action="{{ route('building.amounts.update') }}" data-busy="Saving…" class="mt-4 space-y-4">
                    @csrf
                    <x-error-summary bag="amounts" prefix="amount-" :fields="collect($employer->organizationKind()->occasions())->mapWithKeys(fn ($o) => [$o->column() => $o->label()])->all()" />
                    <fieldset @disabled($readOnly) class="grid gap-4 sm:grid-cols-2">
                        <legend class="sr-only">Dollars for each occasion</legend>
                        @foreach ($employer->organizationKind()->occasions() as $occasion)
                            @php $column = $occasion->column(); @endphp
                            <x-field :name="$column" :id="'amount-'.$column" :label="$occasion->label().', in dollars'" :error="$errors->amounts->first($column) ?: null">
                                <input id="amount-{{ $column }}" name="{{ $column }}" type="text" inputmode="decimal" autocomplete="off" @required($occasion === Occasion::Monthly)
                                       value="{{ old($column, $employer->{$column} === null ? '' : Money::toDollars($employer->{$column})) }}" class="{{ $input }} tabular">
                            </x-field>
                        @endforeach
                    </fieldset>
                    @unless ($readOnly)<x-button type="submit" variant="secondary">Save amounts</x-button>@endunless
                </form>
            </section>
        </div>
    </section>

    <section aria-labelledby="allocations-heading">
        <h2 id="allocations-heading" class="stop-subtitle text-2xl">Latest gifts</h2>
        <p class="mt-1.5 text-muted">Residents are shown by initials and a number. You never see where someone spent, or what they have left.</p>
        @include('employer.partials.recently-given')
    </section>

    <section id="refund-credits" aria-labelledby="refund-credits-heading" class="rule-top scroll-mt-24">
        <h2 id="refund-credits-heading" class="text-xl font-bold tracking-tight">Refund unspent credits</h2>
        <p class="mt-1.5 max-w-3xl text-sm text-muted">
            Credits you haven't given to residents ({{ Money::format($ready) }} now) can go back to the card that paid for them, newest payment first,
            as a Stripe test-mode refund. Simulated purchases are returned as simulated, with no real money. A Local Goods admin decides and tells you why.
        </p>
        @include('partials.correction-request', [
            'for' => 'employer:'.$employer->id, 'context' => \App\Support\CorrectionReasons::EMPLOYER_CREDITS,
            'correction' => $refundCorrection, 'canAsk' => $ready > 0,
            'summary' => 'Refund unspent credits', 'action' => route('employer.correction.store'), 'keyAction' => 'refund-credits',
        ])
    </section>

    @include('building.partials.ai-notice')
</div>
</x-app-shell>
