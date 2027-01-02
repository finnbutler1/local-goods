@php use App\Support\Money; @endphp

<x-app-shell title="Wallet" active="wallet" :balance="$balance"
             :context="collect([$employee->employer->name, $employee->employer->district?->name])->filter()->implode(' · ')">
<header class="pb-6">
    <x-station-sign as="p">{{ $building ? 'Resident' : 'Employee' }}</x-station-sign>
    <h1 class="page-title">Wallet</h1>
    <p class="mt-2 text-sm text-muted"><a href="{{ route('faq') }}" class="font-semibold text-primary underline underline-offset-4">Questions?</a></p>
    @if ($employee->hasOptedOutOfCredits() && ! $employee->hasLeft())
        <p class="mt-2 text-muted" data-opted-out-notice>You have stopped receiving credits. The credits here are still yours to spend. <a href="{{ route('employee.credits') }}" class="font-semibold text-primary underline">Receiving credits</a></p>
    @endif
</header>
<div class="wallet-desk max-w-2xl space-y-6" data-old-links="{{ json_encode(['browse' => route('explore').'#browse', 'pay' => route('pay').'#pay', 'redeem' => route('pay', ['tab' => 'to-go']).'#redeem', 'wallet-tabs' => route('pay')]) }}">
    <div class="wallet-live space-y-6 empty:hidden">
        @include('employee.partials.notices')
        @include('employee.partials.personal-email')
        @include('partials.decided-now', ['url' => route('wallet').'#decided-heading'])
    </div>

    <div class="wallet-top space-y-6">
    <section aria-labelledby="balance-heading" class="wallet-balance">
        <div class="flex items-center justify-between gap-4">
            <h2 id="balance-heading" aria-label="Available balance: {{ Money::format($balance) }}" class="text-[0.8125rem] leading-none font-bold tracking-[0.14em] text-night-muted uppercase">Available balance</h2>
            <span class="text-[0.9375rem] font-extrabold whitespace-nowrap text-on-night">Local Goods</span>
        </div>
        <p class="money mt-3 text-[clamp(2.75rem,2.2rem+2.4vw,3.5rem)] leading-none text-on-night" data-testid="balance">{{ Money::format($balance) }}</p>
        @unless ($employee->hasLeft())
            <p class="mt-4 text-sm text-night-muted">{{ Money::format($employee->monthlyCents()) }} added each month by {{ $employee->employer->name }}</p>
        @endunless
        @unless ($building)
            <p class="mt-1 text-sm text-night-muted">Credits may show on your pay stub. <a href="#history" class="tap-target font-semibold text-on-night underline underline-offset-4">Credits and your paycheck</a></p>
        @endunless
        <p class="mt-1 text-sm text-night-muted">{{ $employee->employer->is_demo || \App\Services\Sandbox\Sandbox::active() ? 'Demo account' : \App\Support\HonestyLabels::REAL_TITLE.': '.\App\Support\HonestyLabels::NO_REAL_MONEY }}</p>
    </section>

    @include('employee.partials.no-credits')

    @if ($ownMonth)
        {{-- A resident's own month (ADR 0062). For their eyes only. --}}
        <section aria-labelledby="own-month-heading" data-own-month class="rounded-2xl border-2 border-frame bg-surface p-4">
            <h2 id="own-month-heading" class="font-semibold">Your {{ $ownMonth->month }}</h2>
            <dl class="mt-3 grid grid-cols-2 gap-4">
                <div>
                    <dt class="text-sm text-muted">Spent this month</dt>
                    <dd class="mt-1 text-2xl font-bold tabular" data-own-spent>{{ Money::format($ownMonth->spentCents) }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-muted">Shops you've tried</dt>
                    <dd class="mt-1 text-2xl font-bold tabular" data-own-shops>{{ $ownMonth->shopsEver }}</dd>
                    <dd class="text-sm text-muted">{{ $ownMonth->shopsThisMonth }} this month</dd>
                </div>
            </dl>
            <p class="mt-3 text-sm text-muted">Only you see this here. Your building manager never sees where you spent, what you bought or what you have left.</p>
        </section>
    @endif
    </div>

    <div class="wallet-recent space-y-8 pt-4">
    @include('employee.partials.waiting')
    @include('partials.decided-recently', ['decided' => $decided])
    <section aria-labelledby="recent-heading">
        <x-station-sign heading-id="recent-heading">Recent redemptions</x-station-sign>
        <ul id="recent-rows" class="ruled-rows mt-4 border-t-0">
            @forelse ($recent as $redemption)
                <li class="flex items-start justify-between gap-3" @if ($loop->index >= \App\Support\ShowMore::RECENT_REDEMPTIONS) data-more @endif>
                    <div class="min-w-0">
                        <p class="font-extrabold break-words">{{ $redemption->merchant->name }} @if ($redemption->isGeneratedDemoActivity()) <x-demo-activity-badge /> @endif</p>
                        @if ($for = $redemption->itemsSummary())
                            <p class="text-sm break-words" data-items>{{ $for }}</p>
                        @endif
                        @include('partials.tax-breakdown', ['tax' => $redemption->taxBreakdown(), 'compact' => true, 'class' => 'text-sm text-muted'])
                        <p class="text-sm text-muted">{{ $redemption->created_at->setTimezone('America/New_York')->format('M j, g:i A') }} <span data-channel>· {{ $redemption->channelLabel() }}</span></p>
                        @include('partials.correction-request', [
                            'for' => 'redemption:'.$redemption->id, 'context' => \App\Support\CorrectionReasons::EMPLOYEE_REDEMPTION,
                            'correction' => $redemption->latestCorrection, 'canAsk' => $redemption->mayAskForRefund(),
                            'summary' => 'Request a correction', 'action' => route('employee.correction.store', $redemption), 'keyAction' => 'refund-order',
                        ])
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="ledger-num text-lg font-semibold">{{ Money::format($redemption->amount_cents) }}</p>
                        <x-status-badge :redemption="$redemption" class="mt-1" />
                        @if ($time = \App\Support\PaymentStatus::of($redemption)->reviewTime()) <p class="mt-1 max-w-36 text-xs text-muted" data-review-time>{{ $time }}</p> @endif
                        @if ($redemption->isRejected())
                            <p class="mt-1 max-w-36 text-xs text-muted">{{ \App\Support\PaymentStatus::of($redemption)->creditsLine() }}</p>
                        @endif
                    </div>
                </li>
            @empty
                <li class="text-muted">No redemptions yet.</li>
            @endforelse
        </ul>
        <x-show-more target="recent-rows" :limit="\App\Support\ShowMore::RECENT_REDEMPTIONS" :loaded="$recent->count()" noun="redemptions"
            :total="$showAllRecent ? null : $recentCount" :reload="route('wallet', ['all_recent' => 1]).'#recent-heading'" />
    </section>
    </div>

    <section id="history" aria-labelledby="history-heading" class="wallet-history scroll-mt-24 pt-4">
        <x-station-sign heading-id="history-heading">Transaction history</x-station-sign>
        <p class="mt-3 text-[0.9375rem] text-muted">Every credit in and out of your wallet, newest first, from the Local Goods ledger.</p>
        @unless ($building)
            <div class="mt-4 max-w-2xl rounded-2xl border-2 border-line px-4 py-3 text-[0.9375rem]" data-paycheck>
                <h3 class="font-bold">Credits and your paycheck</h3>
                <p class="mt-1">{{ \App\Services\Payroll\PaycheckNote::GENERAL }}</p>
                <p class="mt-1 text-sm text-muted">{{ \App\Support\PayrollTax::NOTICE }}. This is not DC sales tax, which shops charge.</p>
            </div>
        @endunless
        <ul id="history-rows" class="ruled-rows mt-4 border-t-0">
            @forelse ($history as $row)
                <li class="flex items-start justify-between gap-3 py-3!" @if ($loop->index >= \App\Support\ShowMore::HISTORY) data-more @endif>
                    <div class="min-w-0">
                        <p class="text-[0.9375rem] font-bold">{{ $row['entry']->employeeDescription() }}</p>
                        @if ($row['entry']->type === \App\Models\CreditLedgerEntry::TYPE_ALLOWANCE && ($note = $payNotes[$row['entry']->credit_allocation_id] ?? null))
                            <p class="text-sm text-muted" data-pay-note>{{ $note }}</p>
                        @endif
                        @if ($row['entry']->type === \App\Models\CreditLedgerEntry::TYPE_REDEMPTION && $row['entry']->redemption)
                            <p class="text-sm text-muted" data-channel>{{ $row['entry']->redemption->channelLabel() }}</p>
                        @endif
                        <p class="text-sm text-muted">{{ $row['entry']->created_at->setTimezone('America/New_York')->format('M j, Y, g:i A') }}</p>
                    </div>
                    <div class="shrink-0 text-right">
                        <p @class(['ledger-num font-semibold', 'font-bold text-ok' => $row['entry']->amount_cents > 0])>
                            {{ $row['entry']->amount_cents > 0 ? '+' : '' }}{{ Money::format($row['entry']->amount_cents) }}
                        </p>
                        <p class="ledger-num text-sm text-muted">Balance {{ Money::format($row['balance_after']) }}</p>
                    </div>
                </li>
            @empty
                <li class="text-muted">No transactions yet. Your {{ $building ? 'building\'s first credits' : 'employer\'s first allowance' }} will show here.</li>
            @endforelse
        </ul>
        <x-show-more target="history-rows" :limit="\App\Support\ShowMore::HISTORY" :loaded="$history->count()" noun="transactions" />
        @if (! $showAllHistory && $historyCount > $history->count())
            <p class="mt-3"><a href="{{ route('wallet', ['history' => 1]) }}#history" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Show all {{ $historyCount }} transactions</a></p>
        @endif
    </section>
</div>
@if ($building)
    <div class="mt-10">@include('building.partials.ai-notice')</div>
@endif
</x-app-shell>
