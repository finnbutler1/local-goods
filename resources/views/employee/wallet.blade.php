@php use App\Support\Money; @endphp

<x-app-shell title="My wallet" active="wallet"
             :context="collect([$employee->employer->name, $employee->employer->district?->name])->filter()->implode(' · ')">
<header class="pb-6">
    <x-station-sign as="p">{{ $building ? 'Resident' : 'Employee' }}</x-station-sign>
    <h1 class="page-title">My wallet</h1>
    <p class="mt-2 text-sm text-muted"><a href="{{ route('faq') }}" class="font-semibold text-primary underline underline-offset-4">Questions?</a></p>
    @if ($employee->hasOptedOutOfCredits() && ! $employee->hasLeft())
        <p class="mt-2 text-muted" data-opted-out-notice>You have stopped receiving credits. The credits here are still yours to spend. <a href="{{ route('employee.credits') }}" class="font-semibold text-primary underline">Receiving credits</a></p>
    @endif
</header>
<div class="wallet-desk max-w-2xl space-y-6">
    @if (($move = \App\Services\Auth\SignInEmailChanges::openFor(auth()->user())) !== null && $move->isByLocalGoods())
        <x-card as="section" aria-labelledby="move-heading" class="space-y-3" data-move-warning>
            <h2 id="move-heading" class="text-2xl font-semibold text-hold">Someone asked us to move your sign-in</h2>
            <p>Local Goods was asked to move it to another address. If that wasn't you, stop it now.</p>
            <form method="POST" action="{{ route('sign-in-email.stop') }}" data-busy="Stopping…">
                @csrf
                <x-button type="submit">Stop this</x-button>
            </form>
        </x-card>
    @endif
    @if ($employee->hasLeft())
        @include('employee.partials.left')
    {{-- A resident who confirmed their address already has one of their own (SignInEmail::movedOut). --}}
    @elseif (\App\Http\Controllers\SignInEmailController::invites(auth()->user()) && ! ($building && auth()->user()->email_verified_at !== null))
        <x-card as="section" aria-labelledby="personal-heading" class="space-y-3" data-personal-email-invite>
            <h2 id="personal-heading" class="text-xl font-bold">Keep this wallet if you {{ $building ? 'move' : 'change jobs' }}</h2>
            <p>Add an email of your own, so nobody but you can reset your password. Your {{ $building ? 'building' : 'employer' }} doesn't see whether you did.</p>
            <div class="flex flex-wrap gap-3">
                <x-button :href="route('sign-in-email')" size="sm">Add a personal email</x-button>
                <form method="POST" action="{{ route('sign-in-email.later') }}" data-busy="Saving…">
                    @csrf
                    <x-button type="submit" size="sm" variant="secondary">Not now</x-button>
                </form>
            </div>
        </x-card>
    @endif
    <div class="wallet-live">
    @include('partials.decided-now', ['url' => route('employee.wallet').'#decided-heading'])
    {{-- Confirmation of the redemption just made, announced to screen readers. Show it at the counter. --}}
    <div aria-live="polite">
        @if ($result)
            @php
                $status = \App\Support\PaymentStatus::of($result);
                $approved = $status->isApproved();
                $when = $result->created_at->setTimezone('America/New_York');
            @endphp
            <section aria-labelledby="confirmation-heading" tabindex="-1" data-flash @class([
                'rounded-3xl border-2 p-6 text-center sm:p-8',
                'border-ok bg-ok-bg text-ok' => $approved,
                'border-hold bg-hold-bg text-hold' => ! $approved,
            ])>
                {{-- A live clock and a gentle pulse show the merchant this is the live app, not a screenshot. --}}
                <span class="relative mx-auto grid size-16 place-items-center">
                    @if ($approved)
                        <span class="absolute inset-0 rounded-full bg-ok opacity-30 motion-safe:animate-ping" aria-hidden="true"></span>
                    @endif
                    <span @class(['relative grid size-16 place-items-center rounded-full text-on-night', 'bg-ok' => $approved, 'bg-hold' => ! $approved]) aria-hidden="true">
                        @if ($approved)
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-9"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>
                        @else
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-9"><circle cx="12" cy="12" r="8.25"/><path d="M12 7.5V12l3 2"/></svg>
                        @endif
                    </span>
                </span>
                <h2 id="confirmation-heading" class="mt-3 text-title font-extrabold tracking-[-0.035em]">{{ $status->heading() }}</h2>
                @if ($approved)
                    <p class="mt-2 inline-flex items-center gap-2 rounded-full bg-surface px-3 py-1 text-sm font-semibold text-ink">
                        <span class="relative flex size-2.5" aria-hidden="true">
                            <span class="absolute inline-flex size-full rounded-full bg-ok opacity-60 motion-safe:animate-ping"></span>
                            <span class="relative inline-flex size-2.5 rounded-full bg-ok"></span>
                        </span>
                        Live · <span class="tabular" role="timer" aria-live="off" aria-label="Current time" data-live-clock>{{ now()->setTimezone('America/New_York')->format('g:i:s A') }}</span>
                    </p>
                @endif
                <p class="tabular mt-2 font-display text-5xl font-semibold text-ink">{{ Money::format($result->amount_cents) }}</p>
                <p class="mt-1 text-lg font-semibold text-ink">{{ $result->merchant->name }}</p>
                @if ($for = $result->itemsSummary())
                    <p class="mt-1 text-ink" data-items>{{ $for }}</p>
                @endif
                @include('partials.tax-breakdown', ['tax' => $result->taxBreakdown(), 'class' => 'mx-auto mt-3 max-w-xs text-left text-sm text-ink'])
                <dl class="mx-auto mt-4 grid max-w-xs grid-cols-2 gap-2 text-left text-sm text-ink">
                    <dt class="text-muted">Confirmation</dt><dd class="tabular text-right font-semibold"><span class="whitespace-nowrap"><span id="confirmation-ref">{{ $result->reference() }}</span> <x-copy-button target="confirmation-ref" what="confirmation number" /></span></dd>
                    <dt class="text-muted">Time</dt><dd class="text-right font-semibold">{{ $when->format('M j, g:i A') }}</dd>
                    <dt class="text-muted">How</dt><dd class="text-right font-semibold" data-channel>{{ $result->channelLabel() }}</dd>
                </dl>
                @if ($result->isInPerson())
                    <p class="mt-2"><x-badge>In person</x-badge></p>
                @endif
                <p class="mx-auto mt-4 max-w-sm font-semibold text-ink" data-charged>{{ $status->employeeCharged() }}</p>
                <p class="mx-auto mt-1 max-w-sm text-ink" data-next>{{ $status->employeeNext() }}</p>
                @if ($time = $status->reviewTime()) <p class="mx-auto mt-2 max-w-sm font-semibold text-ink" data-review-time>{{ $time }}</p> @endif
                <x-button :href="route('employee.wallet')" variant="secondary" class="mt-5 bg-surface">Done</x-button>
                @if (\App\Services\Sandbox\Sandbox::active())
                    {{-- Sandbox only (ADR 0045 addendum): see this sale from the merchant's side. --}}
                    <form method="POST" action="{{ route('sandbox.role') }}" data-busy="Switching…" data-see-as-merchant class="mt-3">
                        @csrf
                        <input type="hidden" name="role" value="merchant">
                        <input type="hidden" name="merchant_id" value="{{ $result->merchant_id }}">
                        <x-button type="submit" variant="secondary" class="bg-surface">See this as the merchant<span class="sr-only"> ({{ $result->merchant->name }})</span></x-button>
                    </form>
                @endif
            </section>
        @endif
    </div>
    </div>

    {{-- One column on a wide screen: the balance and what goes with it (.wallet-top in app.css). --}}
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

    @if (\App\Services\Sandbox\Sandbox::active() && $balance < 500)
        {{-- Sandbox only: credits come from the employer role, not this one. --}}
        <section data-sandbox-no-credits aria-label="Getting credits" class="rounded-2xl border-2 border-accent bg-band p-4">
            <p class="font-semibold">{{ $building ? 'Credits come from your building. Switch to Building manager and press Give credits.' : 'Credits come from your employer. Switch to Employer (HR) and use Give credits to send some to Jordan.' }}</p>
            <form method="POST" action="{{ route('sandbox.role') }}" data-busy="Switching…" class="mt-3">
                @csrf
                <input type="hidden" name="role" value="{{ $building ? 'building_manager' : 'employer' }}">
                @unless ($building)<input type="hidden" name="step" value="1">@endunless
                <x-button type="submit" variant="secondary" class="bg-surface">Switch to {{ $building ? 'Building manager' : 'Employer (HR)' }}</x-button>
            </form>
        </section>
    @endif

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

    @if ($payAgain->isNotEmpty())
        {{-- Straight to the amount at a shop paid lately (ADR 0059). --}}
        <nav aria-labelledby="pay-again-heading" data-pay-again>
            <h2 id="pay-again-heading" class="font-semibold">Pay in person again at</h2>
            <ul class="mt-2 flex flex-wrap gap-2">
                @foreach ($payAgain as $shop)
                    <li><x-button :href="route('employee.wallet', ['tab' => 'in-person', 'pay_merchant' => $shop->id]).'#pay'" variant="secondary" class="bg-surface"><span class="sr-only">Pay in person again at </span>{{ $shop->name }}</x-button></li>
                @endforeach
            </ul>
        </nav>
    @endif

    {{-- Two ways to pay (ADR 0026). Real tabs with arrow keys when JavaScript runs; plain links to ?tab= without it. --}}
    </div>

    <div id="wallet-tabs" class="wallet-tabs scroll-mt-24" data-tabs>
        <div role="tablist" aria-label="How to pay" class="grid grid-cols-2 overflow-hidden rounded-2xl border-2 border-frame bg-surface">
            @foreach ([
                'to-go' => ['Order to go', 'Order ahead, pick it up', '<path d="M6 8h12l-1 12H7L6 8Z"/><path d="M9 8a3 3 0 0 1 6 0"/>'],
                'in-person' => ['Pay in person', 'Show a code at the counter', '<rect x="7" y="3" width="10" height="18" rx="2"/><path d="M10 7h4M10 12h4M10 16h4"/>'],
            ] as $key => [$label, $description, $icon])
                <a role="tab" id="tab-{{ $key }}" href="{{ route('employee.wallet', ['tab' => $key]) }}#wallet-tabs"
                   aria-controls="panel-{{ $key }}" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" tabindex="{{ $tab === $key ? '0' : '-1' }}"
                   class="group relative flex min-h-20 flex-col items-start justify-center gap-0.5 px-3.5 py-3 text-left text-ink not-first:border-l-2 not-first:border-frame hover:bg-primary-tint aria-selected:bg-primary aria-selected:text-on-primary aria-selected:shadow-[inset_0_-6px_0_0_var(--color-on-primary)] sm:min-h-22 sm:px-4">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-6" aria-hidden="true">{!! $icon !!}</svg>
                    <span class="mt-1 text-[1.0625rem] leading-tight font-extrabold group-aria-selected:underline group-aria-selected:decoration-2 group-aria-selected:underline-offset-4">{{ $label }}</span>
                    <span class="text-[0.8125rem] leading-snug font-normal">{{ $description }}</span>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" class="absolute top-2.5 right-2.5 hidden size-5 group-aria-selected:block" aria-hidden="true" data-selected-mark><circle cx="12" cy="12" r="10" stroke-width="2"/><path d="m7.5 12.5 3 3 6-7"/></svg>
                </a>
            @endforeach
        </div>

        <div role="tabpanel" id="panel-to-go" aria-labelledby="tab-to-go" tabindex="0" class="mt-6 space-y-6" @if ($tab !== 'to-go') hidden @endif>
        <x-card as="section" id="redeem" aria-labelledby="redeem-heading" class="scroll-mt-24">
            <x-station-sign heading-id="redeem-heading" class="-mx-5 -mt-5 mb-4 rounded-none rounded-t-[4px] sm:-mx-6 sm:-mt-6 sm:mb-5">Redeem credits</x-station-sign>
            <p class="mt-2 text-[0.9375rem]">Every redemption is checked by Redemption Fraud Detection before the merchant is paid. Larger payments, or several close together that add up, also wait for a person at the BID or Local Goods.</p>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-muted">
                <x-money-mode />
                {{ \App\Support\StripeMode::active()
                    ? 'Merchants are paid through Stripe (test mode) once a redemption clears. Your credits never touch a card.'
                    : (\App\Support\StripeMode::blocked() ? 'Your credits work as usual. Payments to merchants are paused, so the shop is owed this and paid later.'
                    : 'Merchant payouts are simulated on this server: no money moves.') }}
            </p>

            @if ($suspicious)
                <p class="mt-4 border-t-[3px] border-hold bg-hold-bg p-3 text-sm text-hold">
                    Pre-filled with a suspicious pattern: the whole balance, as a round number. Confirm it to see Redemption Fraud Detection check it. A payment this large may wait for a person either way.
                </p>
            @endif

            @if ($menuMerchant === null)
                {{-- Step 1: choose where. "Redeem here" on a merchant card skips straight to step 2. --}}
                <form method="GET" action="{{ route('employee.wallet') }}#redeem" class="mt-5 space-y-4">
                    <x-error-summary :fields="['merchant_id' => ['Merchant', 'merchant_id']]" />
                    <div>
                        <label for="merchant_id" class="block font-semibold">Merchant</label>
                        <select id="merchant_id" name="merchant" required
                                class="mt-1.5 block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 text-ink focus-visible:border-primary"
                                @error('merchant_id') aria-invalid="true" aria-describedby="merchant-error" @enderror>
                            <option value="">Choose a merchant</option>
                            @foreach ($merchants as $merchant)
                                <option value="{{ $merchant->id }}">{{ $merchant->name }} ({{ $merchant->groupLabel() }})</option>
                            @endforeach
                        </select>
                        @error('merchant_id') <p id="merchant-error" class="mt-1.5 text-sm font-semibold text-hold">{{ $message }}</p> @enderror
                    </div>
                    <x-button type="submit" size="lg" class="w-full">Show menu</x-button>
                    @cannot('redeem')
                        <p class="text-sm text-muted">Read-only: judges can see the menus but can't make redemptions.</p>
                    @endcannot
                </form>
            @else
                @php $quantities = old('items', []); @endphp
                {{-- Step 2: pick from the menu (display only: Redemption Fraud Detection sees just the total, ADR 0023). --}}
                <form method="POST" action="{{ route('employee.redeem') }}" data-busy="Checking your payment. This can take a few seconds." data-basket class="mt-5 space-y-5">
                    @csrf
                    <x-request-key action="order" />
                    <x-error-summary :others="true" :fields="['items' => ['Menu', 'items'], 'amount' => ['Amount', 'amount']]" />
                    <input type="hidden" name="merchant_id" value="{{ $menuMerchant->id }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <p class="text-lg font-semibold">At {{ $menuMerchant->name }}</p>
                        <a href="{{ route('employee.wallet') }}#redeem" class="tap-target text-sm font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Change merchant</a>
                    </div>

                    @include('employee.partials.basket-fields', ['prefix' => '', 'menu' => $menu, 'quantities' => $quantities, 'amount' => old('amount', $prefill['amount'])])

                    @can('redeem')
                        <x-button type="submit" variant="accent" size="lg" class="w-full">Confirm redemption</x-button>
                    @else
                        <x-button type="submit" variant="accent" size="lg" class="w-full" disabled aria-describedby="read-only-note">Confirm redemption</x-button>
                        <p id="read-only-note" class="text-sm text-muted">Read-only: judges can't make redemptions.</p>
                    @endcan
                </form>
            @endif
        </x-card>

        <section id="browse" aria-labelledby="browse-heading" class="scroll-mt-24">
            <x-station-sign heading-id="browse-heading">Where you can spend</x-station-sign>
            <p class="mt-3 text-[0.9375rem] text-muted">Independent businesses in the {{ $employee->employer->district?->name ?? 'district' }}.@if ($employee->employer->is_demo || \App\Services\Sandbox\Sandbox::active()) All are fictional in this demo.@endif</p>

            @php
                $walletDistrict = $employee->employer->district;
                // The merchants listed below, as stops on the stored district boundary (no outside map service).
                $mapStops = $browse->filter(fn ($m) => $m->latitude !== null && $m->longitude !== null)->map(fn ($m) => [
                    'name' => $m->name, 'lat' => (float) $m->latitude, 'lng' => (float) $m->longitude, 'href' => '#merchant-'.$m->id,
                ])->values()->all();
            @endphp
            @if ($mapStops !== [])
                <x-district-diagram id="wallet-map" class="mt-4" :stops="$mapStops" local="" :district="$walletDistrict"
                    :title="'Map of the '.($walletDistrict?->shortName() ?? 'local').' district with '.count($mapStops).' demo merchants you can spend at. Each stop links to the merchant in the list below.'">
                    {{-- The same stops as plain text: each links to its place in the list, with its block when we have one. --}}
                    <ul class="mt-3 grid gap-x-6 sm:grid-cols-2" aria-label="Merchants on the map" data-map-stops>
                        @foreach ($mapStops as $stop)
                            @php($stopMerchant = $browse->firstWhere('id', (int) substr($stop['href'], 10)))
                            <li>
                                <a href="{{ $stop['href'] }}" data-merchant-link class="tap-target text-[0.9375rem] font-bold text-primary underline decoration-2 underline-offset-4 hover:decoration-accent">{{ $stop['name'] }}</a>@if ($stopMerchant)<span class="text-sm text-muted"> · {{ $stopMerchant->groupLabel() }}@if (filled($stopMerchant->address)) · {{ $stopMerchant->address }}@endif</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </x-district-diagram>
            @endif

            <form method="GET" action="{{ route('employee.wallet') }}#browse" role="search" class="mt-4 flex gap-2">
                @if ($group !== '')<input type="hidden" name="group" value="{{ $group }}">@endif
                <label for="merchant-search" class="sr-only">Search merchants</label>
                <input id="merchant-search" name="q" type="search" value="{{ $search }}" placeholder="Search by name or street"
                       class="min-w-0 flex-1 rounded-xl border-2 border-muted bg-surface px-3 py-2.5 focus-visible:border-primary">
                <x-button type="submit" size="sm">Search</x-button>
            </form>

            <ul class="mt-3 flex flex-wrap gap-2" aria-label="Filter by kind of business">
                @foreach (collect(['' => 'All'])->merge($groups) as $value => $label)
                    <li>
                        <a href="{{ route('employee.wallet', array_filter(['group' => $value, 'q' => $search])) }}#browse"
                           @if ($group === (string) $value) aria-current="true" @endif
                           class="tap-target inline-block rounded-full border-2 border-frame px-4 py-1.5 text-[0.9375rem] font-bold text-ink hover:bg-band aria-[current=true]:bg-ink aria-[current=true]:text-page">{{ $label }}</a>
                    </li>
                @endforeach
            </ul>

            @php($groupLabel = $group !== '' ? \App\Support\MerchantGroups::label($group) : null)
            {{-- Polite count of what the filter and search show (the page reloads, so it is also read in order). --}}
            <p role="status" data-merchant-count class="mt-3 text-sm text-muted">
                @if ($browse->isNotEmpty())
                    {{ $browse->count() }} {{ str('merchant')->plural($browse->count()) }}{{ $groupLabel ? ' in '.$groupLabel : '' }}{{ $search !== '' ? ' matching "'.$search.'"' : '' }}
                @endif
            </p>

            @if ($browse->isEmpty())
                <p class="ledger-note mt-4 border-dashed text-muted">
                    No merchants match{{ $search !== '' ? ' "'.$search.'"' : '' }}{{ $groupLabel ? ' in '.$groupLabel : '' }}.
                    <a href="{{ route('employee.wallet') }}#browse" class="font-semibold text-primary underline underline-offset-4">Show all merchants</a>
                </p>
            @else
                <ul class="merchant-line mt-5">
                    @foreach ($browse as $merchant)
                        <li id="merchant-{{ $merchant->id }}" tabindex="-1" class="card-link scroll-mt-24 focus:outline-none focus-visible:ring-[3px] focus-visible:ring-focus">
                            <p class="text-[1.0625rem] font-extrabold">{{ $merchant->name }}</p>
                            <p class="text-sm text-muted"><span data-merchant-group>{{ $merchant->groupLabel() }}</span> · {{ $merchant->address }}</p>
                            <a href="{{ route('employee.wallet', ['merchant' => $merchant->id]) }}#redeem"
                               class="tap-target mt-2 min-h-6 self-start text-[0.9375rem] font-bold text-primary underline decoration-2 underline-offset-4 hover:decoration-accent stretched-link">
                                Redeem here<span class="sr-only"> at {{ $merchant->name }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
        </div>

        <div role="tabpanel" id="panel-in-person" aria-labelledby="tab-in-person" tabindex="0" class="mt-6" @if ($tab !== 'in-person') hidden @endif>
            @include('employee.partials.pay-in-person')
        </div>
    </div>

    <div class="wallet-recent space-y-8 pt-4">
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
            :total="$showAllRecent ? null : $recentCount" :reload="route('employee.wallet', ['all_recent' => 1]).'#recent-heading'" />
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
            <p class="mt-3"><a href="{{ route('employee.wallet', ['history' => 1]) }}#history" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Show all {{ $historyCount }} transactions</a></p>
        @endif
    </section>
</div>
@if ($building)
    <div class="mt-10">@include('building.partials.ai-notice')</div>
@endif
</x-app-shell>
