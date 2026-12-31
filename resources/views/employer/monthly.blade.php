{{-- Repeat last month (ADR 0061). Who got a monthly gift last month, with today's amounts. Never what
     anyone spent or has left. The totals follow the ticks (resources/js/monthly.js); without the
     script they are the total of the rows ticked for HR, and the server checks everything again. --}}
@php
    use App\Services\MonthlyGifts;
    use App\Support\Money;
    $rows = collect($plan['rows']);
    $month = $plan['month']->format('F Y');
    $lastMonth = $plan['last']->format('F');
    $ticked = MonthlyGifts::total($plan['rows'], MonthlyGifts::REPEAT);
    $tickedPeople = $rows->where('status', MonthlyGifts::REPEAT)->count();
    $waiting = $rows->whereIn('status', MonthlyGifts::CAN_RECEIVE);
    $given = $rows->where('status', MonthlyGifts::DONE);
    $mayApprove = $plan['open'] && ! $readOnly && ! $termsPending && ! $givingPaused;
    $short = max(0, $ticked - $plan['balance']);
    $overBudget = $plan['budget_left'] === null ? 0 : max(0, $ticked - $plan['budget_left']);
    $says = [
        MonthlyGifts::REPEAT => 'Same as last month',
        MonthlyGifts::NEW => 'New: tick to include',
        MonthlyGifts::SKIPPED => "Not in {$lastMonth}: tick to include",
        MonthlyGifts::DONE => 'Already given',
        MonthlyGifts::LEFT => $employer->isBuilding() ? 'Moved out: gets nothing' : 'Left: gets nothing',
        MonthlyGifts::OPTED_OUT => 'Opted out: gets nothing',
        MonthlyGifts::NO_ACCESS => 'No access to their wallet: gets nothing',
    ];
@endphp
<x-app-shell title="Repeat Last Month" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">{{ $employer->organizationKind()->label() }} · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Repeat Last Month</h1>
        <p class="page-lede">{{ $month }}: everyone who got a monthly gift in {{ $lastMonth }}, with today's amounts. Nobody gets anything until you approve.</p>
        <p class="mt-2 text-muted">Nothing here happens by itself: no gift is scheduled and no card is charged.</p>
        <p class="mt-2 flex flex-wrap gap-x-6 gap-y-2">
            @if ($next)
                <a href="{{ route($employer->organizationKind()->page('employer.monthly')) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to this month</a>
            @else
                <a href="{{ route($employer->organizationKind()->page('employer.monthly'), ['month' => 'next']) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Look ahead to {{ $plan['month']->copy()->addMonthNoOverflow()->format('F') }}</a>
            @endif
            <a href="{{ $employer->isBuilding() ? route('building.give') : route('employer.dashboard').'#allocate' }}" class="tap-target font-semibold text-primary underline underline-offset-4">Give credits another way</a>
        </p>
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't give credits.</p>
    @elseif ($termsPending)
        <p class="ledger-note text-sm" data-terms-pending-note>{{ \App\Services\Employers\EmployerTerms::message($employer) }} <a href="{{ route('employer.dashboard') }}#terms" class="font-semibold text-primary underline underline-offset-4">Go to the terms</a></p>
    @elseif ($givingPaused)
        <p class="ledger-note text-sm">{{ $givingPaused }}</p>
    @elseif (! $plan['open'])
        <p class="ledger-note text-sm" data-not-yet><span class="font-semibold">Only a look ahead.</span> You can approve it from {{ $plan['month']->format('F j') }}. The list may change before then.</p>
    @endif

    @if ($rows->isEmpty())
        <p class="ledger-note border-dashed text-muted">Nobody is on your list yet. <a href="{{ route($employer->organizationKind()->page('employer.people')) }}" class="font-semibold text-primary underline underline-offset-4">Add people</a></p>
    @else
        @if ($given->isNotEmpty() && $waiting->isEmpty())
            <p class="ledger-note" data-month-done><span class="font-semibold">{{ $month }} is done.</span> {{ $given->count() === 1 ? '1 person has' : $given->count().' people have' }} this month's gift, {{ Money::format((int) $given->sum('cents')) }} in all.</p>
        @endif

        <form method="POST" action="{{ route('employer.monthly.store') }}" data-busy="Giving credits…" class="space-y-8"
              data-monthly data-balance="{{ $plan['balance'] }}" @if ($plan['budget_left'] !== null) data-budget="{{ $plan['budget_left'] }}" @endif>
            @csrf
            <x-request-key action="monthly-gifts" />
            <input type="hidden" name="month" value="{{ $plan['month']->format('Y-m') }}">
            <input type="hidden" name="seen" value="{{ $plan['seen'] }}">
            <x-error-summary :fields="['employee_ids' => ['Who', 'monthly-list'], 'tax_cover' => ['Who covers the tax', 'monthly-tax']]" id="monthly-error" />

            <div id="monthly-list" tabindex="-1">
                <x-rtable label="{{ $month }} list" sticky>
                    <table data-rtable="stack" class="w-full text-left">
                        <caption class="sr-only">{{ $month }}: who gets a monthly gift</caption>
                        <thead><tr><th scope="col">Who</th><th scope="col">{{ $lastMonth }}</th><th scope="col">{{ $plan['month']->format('F') }}</th><th scope="col">Note</th></tr></thead>
                        <tbody>
                            @foreach ($plan['rows'] as $row)
                                @php
                                    $can = in_array($row['status'], MonthlyGifts::CAN_RECEIVE, true);
                                    $changed = $row['status'] === MonthlyGifts::REPEAT && $row['last_cents'] !== $row['cents'];
                                @endphp
                                <tr data-monthly-row="{{ $row['status'] }}">
                                    <td data-primary>
                                        @if ($can)
                                            <label class="flex min-h-11 items-center gap-3">
                                                <input type="checkbox" name="employee_ids[]" value="{{ $row['employee']->id }}" data-cents="{{ $row['cents'] }}" class="size-5 accent-primary"
                                                       @checked($row['status'] === MonthlyGifts::REPEAT) @disabled(! $mayApprove)>
                                                <span>{{ $row['employee']->publicLabel() }}</span>
                                            </label>
                                        @else
                                            <span class="flex min-h-11 items-center text-muted">{{ $row['employee']->publicLabel() }}</span>
                                        @endif
                                    </td>
                                    <td data-label="{{ $lastMonth }}" class="tabular">{{ $row['last_cents'] === null ? '—' : Money::format($row['last_cents']) }}</td>
                                    <td data-label="{{ $plan['month']->format('F') }}" class="tabular">{{ $can || $row['status'] === MonthlyGifts::DONE ? Money::format($row['cents']) : '—' }}</td>
                                    <td data-label="Note">
                                        @if ($changed)
                                            <x-badge tone="hold" :wrap="true">Amount changed</x-badge>
                                        @else
                                            {{ $says[$row['status']] }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-rtable>
            </div>

            @if ($waiting->isNotEmpty())
                <x-card class="max-w-2xl space-y-4">
                    <dl class="space-y-2" aria-live="polite">
                        <div class="flex justify-between gap-4"><dt data-monthly-people>{{ $tickedPeople === 1 ? '1 person' : $tickedPeople.' people' }} ticked</dt><dd class="money tabular font-bold" data-monthly-total>{{ Money::format($ticked) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt>Credits ready to give</dt><dd class="tabular">{{ Money::format($plan['balance']) }}</dd></div>
                        @if ($plan['budget_left'] !== null)
                            <div class="flex justify-between gap-4"><dt>Left in your {{ $plan['month']->format('F') }} budget</dt><dd class="tabular">{{ Money::format($plan['budget_left']) }}</dd></div>
                        @endif
                    </dl>
                    <p data-monthly-short @if ($short === 0) hidden @endif class="rounded-lg bg-hold-bg px-3 py-2 text-hold">
                        You need <strong data-monthly-missing>{{ Money::format($short) }}</strong> more in credits.
                        <a href="{{ route('employer.dashboard', ['buy' => Money::toDollars($short)]) }}#buy" data-monthly-buy="{{ route('employer.dashboard') }}" class="font-semibold underline underline-offset-4">Buy the missing <span data-monthly-missing>{{ Money::format($short) }}</span></a>.
                        It only fills in the form: you decide there.
                    </p>
                    <p data-monthly-over @if ($overBudget === 0) hidden @endif class="rounded-lg bg-hold-bg px-3 py-2 text-hold">
                        That is <strong data-monthly-over-by>{{ Money::format($overBudget) }}</strong> over this month's budget. Untick someone, or <a href="{{ route('employer.dashboard') }}#program" class="font-semibold underline underline-offset-4">raise the budget</a>.
                    </p>
                    @unless ($employer->isBuilding())
                        <fieldset @disabled(! $mayApprove) class="space-y-2">
                            <legend class="sr-only">Payroll tax</legend>
                            <p class="text-sm" data-last-cover="{{ $plan['last_cover']?->value ?? 'none' }}">
                                @if ($plan['last_cover'] !== null)
                                    <strong>{{ $lastMonth }}'s choice is filled in: {{ lcfirst($plan['last_cover']->label()) }}.</strong> Check it, or change it.
                                @else
                                    {{ $lastMonth }}'s monthly gifts have no single choice recorded, so please choose.
                                @endif
                            </p>
                            @include('employer.partials.tax-estimate', ['id' => 'monthly-tax', 'mode' => 'monthly', 'choose' => true, 'selected' => old('tax_cover', $plan['last_cover']?->value),
                                'amounts' => $rows->where('status', MonthlyGifts::REPEAT)->pluck('cents')->all(), 'wrong' => $errors->has('tax_cover') ? 'monthly-error' : null])
                        </fieldset>
                    @endunless
                    @if ($mayApprove)
                        <x-button type="submit" variant="accent" class="max-sm:w-full">Approve and give the credits</x-button>
                        <p class="text-sm text-muted">Everyone ticked gets their credits at once, or nobody does.</p>
                    @endif
                </x-card>
            @endif
        </form>
    @endif
</div>
</x-app-shell>
