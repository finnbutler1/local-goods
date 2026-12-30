{{-- Every building one manager runs, side by side, with a combined total (ADR 0062). Only figures each building's own report shows. --}}
@php
    use App\Services\Buildings\AllBuildings;
    use App\Services\Reports\EmployerReport;
    use App\Support\Money;
    $most = max(1, ...array_map(fn ($kind) => $kind['cents'], $all['kinds']) ?: [1]);
@endphp
<x-app-shell title="All Buildings" active="reports" context="All your buildings">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">Your buildings</x-station-sign>
        <h1 class="page-title">All Buildings</h1>
        <p class="page-lede">{{ $period->label() }}{{ $open ? '' : ', so far' }}: your {{ count($all['buildings']) === 1 ? 'building' : count($all['buildings']).' buildings' }} side by side, and all together.</p>
        <p class="mt-3 inline-block border border-frame px-2 py-1 text-sm font-semibold text-ink">{{ $honesty }}</p>
    </header>

    <div class="print-hide flex flex-wrap items-end gap-3">
        <form method="GET" action="{{ route('building.all') }}" class="flex max-w-full flex-wrap items-end gap-3">
            <div class="min-w-0 max-w-full">
                <label for="period" class="block text-sm font-semibold">Month or quarter</label>
                <select id="period" name="period" class="mt-1 block min-h-11 w-full max-w-full rounded-xl border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary">
                    @foreach ($choices as $choice)
                        <option value="{{ $choice->key }}" @selected($choice->key === $period->key)>{{ $choice->label() }}{{ $choice->isOpen(now()) ? '' : ', so far' }}</option>
                    @endforeach
                </select>
            </div>
            <x-button type="submit" variant="secondary">Show</x-button>
        </form>
        <x-button data-print>Print or save as PDF</x-button>
        <a href="{{ route('building.all.csv', ['period' => $period->key]) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Download as a spreadsheet (CSV)</a>
    </div>

    <section aria-labelledby="side-heading" class="space-y-4">
        <h2 id="side-heading" class="stop-subtitle text-2xl">Side by side</h2>
        <x-rtable label="Your buildings side by side">
            <table data-rtable="stack" class="w-full text-left sm:[&_td]:border-b sm:[&_td]:border-line sm:[&_td]:py-3" data-all-buildings>
                <caption class="sr-only">Your buildings side by side, {{ $period->label() }}</caption>
                <thead><tr><th scope="col">Figure</th>@foreach ($all['buildings'] as $building)<th scope="col">{{ $building['name'] }}</th>@endforeach<th scope="col">All together</th></tr></thead>
                <tbody>
                    @foreach (AllBuildings::FIGURES as $figure => [$label, $unit, $hides, $note])
                        <tr data-figure="{{ $figure }}">
                            <td data-primary>{{ $label }}@if ($note)<span class="block text-sm font-normal text-muted">{{ $note }}</span>@endif</td>
                            @foreach ($all['buildings'] as $building)
                                <td data-label="{{ $building['name'] }}" class="tabular">{{ AllBuildings::show($figure, $building['values'][$figure]) }}</td>
                            @endforeach
                            <td data-label="All together" class="tabular font-bold">{{ AllBuildings::show($figure, $all['total'][$figure]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
        @if ($all['left_out'] !== [])
            <p class="ledger-note max-w-3xl" data-left-out>
                <span class="font-semibold">What residents spent leaves out {{ implode(' and ', $all['left_out']) }}, in the total too.</span>
                {{ $open || \App\Services\Sandbox\Sandbox::active() ? EmployerReport::SMALL_BUILDING : 'It isn\'t ready to show yet: it needs enough people first, to help keep each person\'s spending private.' }}
            </p>
        @endif
        @if ($all['paid_left_out'] !== [])
            <p class="ledger-note max-w-3xl text-sm">“Paid to shops” leaves out {{ implode(' and ', $all['paid_left_out']) }}: too few people's payments to show it.</p>
        @endif
        <p class="max-w-3xl text-sm text-muted">The total only adds up what each building's own report shows.</p>
    </section>

    <section aria-labelledby="kinds-heading" class="space-y-4">
        <h2 id="kinds-heading" class="stop-subtitle text-2xl">Spending by kind of shop, all together</h2>
        @if ($all['kinds'] === [])
            <p class="text-muted">{{ $open ? 'Nothing to show: no spending, or too few people to split it.' : 'Shown when the '.$period->unit().' is finished, on '.$period->opensOn()->format('F j, Y').'.' }}</p>
        @else
            <dl class="max-w-3xl space-y-3">
                @foreach ($all['kinds'] as $kind)
                    <div>
                        <div class="flex flex-wrap justify-between gap-x-4"><dt class="font-semibold">{{ $kind['label'] }}</dt><dd class="tabular">{{ Money::format($kind['cents']) }}</dd></div>
                        @if ($kind['cents'] > 0)
                            <div aria-hidden="true" class="report-bar mt-1 h-4 border-2 border-ink bg-primary w-[{{ max(2, (int) round(100 * $kind['cents'] / $most)) }}%]"></div>
                        @endif
                    </div>
                @endforeach
            </dl>
        @endif
    </section>

    @include('building.partials.ai-notice')
    <p class="print-hide"><a href="{{ route('building.reports', ['period' => $period->key]) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Open one building's report</a></p>
</div>
</x-app-shell>
