@php
    use App\Support\Money;

    $month = $impact['this_month'];
    $all = $impact['all_time'];
    $monthName = $impact['month']->format('F');
@endphp

<x-app-shell title="Impact" active="impact"
             :context="$bid ? $bid->name.' BID · '.$bid->city : $district->name">
<div class="admin-desk space-y-14">
    <header>
        <x-station-sign as="p">{{ $bid ? $bid->name.' BID' : $district->name }} · Impact</x-station-sign>
        <h1 class="page-title">Impact</h1>
        <x-viewing-district />
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">What the program did for the district</p>
        <p class="page-lede">
            Dollars spent at independent merchants, and who took part. Every number is read from the credit ledger and uses
            the same definitions as the employer dashboards, so the two always agree. Employees are counted, never named.
        </p>
        <p class="mt-4 inline-block border border-frame px-2 py-1 text-sm font-semibold text-ink">
            @if (\App\Support\HonestyLabels::demoForDistrict($district))
                Demo data: all people and transactions are fictional.
            @else
                <span data-honesty-real>{{ \App\Support\HonestyLabels::realLine() }}</span>
            @endif
        </p>
        <p class="mt-4 max-w-[42rem] text-sm">
            Looking ahead:
            <a href="{{ route('projection') }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">the impact projection</a>
            for this district, DC and nationally, and the
            <a href="{{ route('business-model') }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">business model</a>
            behind it (both projections, not results).
        </p>
        <p class="mt-2 max-w-[42rem] text-sm">
            <a href="{{ route('bid-admin.impact.csv') }}" class="tap-target font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Download the district's aggregate data (CSV)</a>:
            counts and totals only, no names. The BID can export it at any time.
        </p>
    </header>

    @if (! $impact['has_activity'])
        <section aria-labelledby="empty-heading" class="ledger-note border-dashed px-6 py-12">
            <h2 id="empty-heading" class="stop-subtitle">No cleared redemptions yet</h2>
            <p class="mt-2 max-w-md text-muted">
                Once employees spend their credits and the redemptions clear, the dollars spent, merchants reached and
                weekly trend appear here.
                @if ($impact['held_count'] > 0)
                    {{ Money::format($impact['held_cents']) }} is held for review and not counted yet.
                @endif
            </p>
            <p class="mt-4 text-sm text-muted">
                {{ $impact['employers_total'] }} {{ Str::plural('employer', $impact['employers_total']) }},
                {{ $impact['enrolled'] }} enrolled {{ Str::plural('employee', $impact['enrolled']) }} and
                {{ $impact['merchants_total'] }} participating {{ Str::plural('merchant', $impact['merchants_total']) }} so far.
            </p>
        </section>
    @else
        <section aria-labelledby="totals-heading">
            <h2 id="totals-heading" class="stop-subtitle text-2xl">{{ $monthName }} so far, and since launch</h2>

            @php
                $tiles = [
                    [
                        'label' => 'Spent at independent merchants',
                        'value' => Money::format($month['spent_cents']),
                        'unit' => $impact['refunded']['this_month'] > 0 ? 'net of refunds' : null,
                        'detail' => Money::format($all['spent_cents']).' since launch'.($impact['refunded']['all_time'] > 0 ? ' (net of refunds)' : '').($impact['held_count'] > 0 ? ' · '.Money::format($impact['held_cents']).' more waiting for review' : ''),
                        'how' => 'The total of cleared redemptions: each is one "merchant earned" entry in the ledger, written only when a redemption clears. Held and denied redemptions are left out. A redemption counts in the month it happened, in Washington, DC time, even if a person cleared it later. A completed refund comes off in the month it completed; one still being processed isn\'t taken off yet. The same total as "Spent locally" on the employer dashboards, added up.',
                        'night' => true,
                    ],
                    [
                        'label' => 'Merchants reached',
                        'value' => $month['merchants'].' of '.$impact['merchants_total'],
                        'unit' => 'participating',
                        'detail' => $all['merchants'].' since launch',
                        'how' => 'Different merchants with at least one cleared redemption, out of every merchant taking part in the BID.'.(\App\Support\HonestyLabels::demoForDistrict($district) ? ' All are fictional demo businesses, never the real candidates under eligibility review.' : ''),
                    ],
                    [
                        'label' => 'Employees participating',
                        'value' => number_format($month['employees']),
                        'unit' => 'of '.$impact['enrolled'].' enrolled',
                        'detail' => $all['employees'].' since launch',
                        'how' => 'Employees with at least one cleared redemption, counted only: this page never shows who. This month\'s number is "Employees who got out" from each employer dashboard, added up.',
                    ],
                    [
                        'label' => 'Employers participating',
                        'value' => $month['employers'].' of '.$impact['employers_total'],
                        'detail' => $all['employers'].' since launch',
                        'how' => 'Employers with at least one employee who had a cleared redemption, out of every employer in the program.',
                    ],
                ];
            @endphp
            <dl class="mt-6 grid gap-x-6 gap-y-10 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($tiles as $tile)
                    @php $night = $tile['night'] ?? false; @endphp
                    <div @class(['flex flex-col pt-4', 'rule-heavy' => $night, 'rule-top' => ! $night])>
                        <dt class="figure-label">{{ $tile['label'] }}</dt>
                        <dd class="mt-2">
                            <span @class(['money', 'text-5xl text-primary' => $night, 'text-4xl' => ! $night])>{{ $tile['value'] }}</span>
                            @if (isset($tile['unit']))<span class="font-semibold text-muted"> {{ $tile['unit'] }}</span>@endif
                        </dd>
                        <dd class="mt-1 text-sm text-muted">{{ $monthName }} so far · {{ $tile['detail'] }}</dd>
                        <dd class="mt-3 border-t border-line pt-2 text-sm">
                            <details>
                                <summary class="cursor-pointer font-semibold text-primary">How we count this</summary>
                                <p class="mt-1 text-muted">{{ $tile['how'] }}</p>
                            </details>
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section aria-labelledby="trend-heading" class="rule-heavy">
            @php
                $weeks = $impact['weeks'];
                $max = max(1, max(array_column($weeks, 'cents')));
            @endphp
            <h2 id="trend-heading" class="stop-subtitle">Spent at independent merchants per week, last {{ count($weeks) }} weeks</h2>
            <p class="mt-1 text-sm text-muted">Monday to Sunday. The last bar is this week so far.</p>

            @if (array_sum(array_column($weeks, 'cents')) === 0)
                <p class="ledger-note mt-6 text-muted">No cleared redemptions in the last {{ count($weeks) }} weeks.</p>
            @else
                {{-- Bars are hidden from screen readers: the sentence under them sums them up and
                     "Show as a table" has every week's numbers. Hover or tap a bar for its week. --}}
                <div class="mt-6 flex h-52 items-end gap-1.5 border-b border-muted/40 sm:gap-3" aria-hidden="true">
                    @foreach ($weeks as $week)
                        <div class="group relative flex h-full flex-1 items-end justify-center" data-bar>
                            <div class="w-full max-w-14 bg-primary transition-colors group-hover:bg-primary-hover group-data-open:bg-primary-hover"
                                 style="height: {{ max(2, round(100 * $week['cents'] / $max)) }}%"></div>
                            <div @class(['pointer-events-none absolute bottom-full z-10 mb-2 hidden w-max rounded-lg bg-night px-2.5 py-1.5 text-xs text-on-night group-hover:block group-data-open:block', 'left-0' => $loop->first, 'right-0' => $loop->last, 'left-1/2 -translate-x-1/2' => ! $loop->first && ! $loop->last])>
                                <span class="font-semibold">Week of {{ $week['start']->format('M j') }}</span><br>
                                {{ Money::format($week['cents']) }}{{ $week['refunded_cents'] > 0 ? ' net of refunds' : '' }} · {{ $week['visits'] }} {{ Str::plural('visit', $week['visits']) }}
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="tabular mt-1.5 flex gap-1.5 text-center text-xs text-muted sm:gap-3" aria-hidden="true">
                    @foreach ($weeks as $i => $week)
                        <span class="flex-1">{{ $i % 2 === count($weeks) % 2 ? '' : $week['start']->format('M j') }}</span>
                    @endforeach
                </div>
                @php $peak = collect($weeks)->sortByDesc('cents')->first(); @endphp
                <p class="mt-3 text-sm">
                    <span class="money">{{ Money::format($weeks[count($weeks) - 1]['cents']) }}</span> so far this week,
                    out of a peak of <span class="money">{{ Money::format($peak['cents']) }}</span> (week of {{ $peak['start']->format('M j') }}).
                </p>
            @endif

            <details class="mt-3 text-sm">
                <summary class="cursor-pointer font-semibold text-primary">Show as a table</summary>
                <table data-rtable="fit" class="mt-2 w-full text-left">
                    <caption class="sr-only">Cleared redemptions and dollars spent at independent merchants per week</caption>
                    <thead class="text-muted"><tr><th scope="col" class="py-1 font-semibold">Week of</th><th scope="col" class="py-1 text-right font-semibold">Visits</th><th scope="col" class="py-1 text-right font-semibold">Spent</th></tr></thead>
                    <tbody class="tabular divide-y divide-line/70">
                        @foreach ($weeks as $week)
                            <tr><th scope="row" class="py-1 font-normal">{{ $week['start']->format('M j') }}</th><td class="py-1 text-right">{{ $week['visits'] }}</td><td class="py-1 text-right">{{ Money::format($week['cents']) }}@if ($week['refunded_cents'] > 0) <span class="text-muted">(net of {{ Money::format($week['refunded_cents']) }} refunded)</span>@endif</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </details>
            <details class="mt-2 text-sm">
                <summary class="cursor-pointer font-semibold text-primary">How we count this</summary>
                <p class="mt-1 text-muted">Cleared redemptions by the week they happened, in Washington, DC time, less refunds in the week they completed: the employer dashboards' weekly trend, added up across employers.</p>
            </details>
        </section>

        <section aria-labelledby="employers-heading" class="rule-heavy">
            <h2 id="employers-heading" class="stop-subtitle">Employer engagement, {{ $monthName }} so far</h2>
            <p class="mt-1 text-sm text-muted">Each row is the employer's own HR dashboard, unchanged, so the numbers match what HR sees.</p>

            <x-rtable class="mt-3" label="Employer engagement table">
                <table data-rtable="stack" class="w-full min-w-2xl text-left">
                    <caption class="sr-only">Each employer's engagement this month, as shown on its HR dashboard</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr>
                            <th scope="col" class="px-5 py-3 font-semibold">Employer</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Employees who got out</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Visits out of the office</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Local businesses visited</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">First-time visits</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Spent locally</th>
                        </tr>
                    </thead>
                    <tbody class="tabular divide-y divide-line/70">
                        @foreach ($impact['employers'] as ['employer' => $employer, 'metrics' => $m])
                            <tr>
                                <th scope="row" data-primary class="px-5 py-3 font-semibold">{{ $employer->name }}</th>
                                <td data-label="Employees who got out" class="px-5 py-3 text-right">{{ $m['redeemers'] }} of {{ $m['enrolled'] }} <span class="text-sm text-muted">({{ $m['participation_pct'] }}%)</span></td>
                                <td data-label="Visits out of the office" class="px-5 py-3 text-right">{{ $m['visits'] }}</td>
                                <td data-label="Local businesses visited" class="px-5 py-3 text-right">{{ $m['businesses'] }} of {{ $m['participating'] }}</td>
                                <td data-label="First-time visits" class="px-5 py-3 text-right">{{ $m['first_visits'] }}</td>
                                <td data-label="Spent locally" class="px-5 py-3 text-right">{{ Money::format($m['spent_cents']) }}@if ($m['refunded_cents'] > 0)<span class="block text-sm text-muted" data-net-of-refunds>net of refunds</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            <details class="mt-2 text-sm">
                <summary class="cursor-pointer font-semibold text-primary">How we count this</summary>
                <p class="mt-1 text-muted">
                    The same definitions as the employer dashboard: employees with at least one cleared redemption this month, out of those enrolled;
                    each cleared redemption is one visit; different businesses visited, out of every participating business; a first-time visit is
                    someone going to a business they had never redeemed at before; spent locally is the total of cleared redemptions, less refunds completed this month.
                </p>
            </details>
        </section>

        @if ($impact['recirculation_cents'] !== null)
            <section aria-labelledby="estimate-heading" class="border-2 border-dashed border-edge bg-band p-6 sm:p-8" data-recirculation-estimate>
                <h2 id="estimate-heading" class="stop-subtitle">How much of this spending might stay local</h2>
                <div class="mt-3">
                    @include('partials.recirculation-evidence', ['districtName' => $district->shortName()])
                </div>
                <p class="mt-3 max-w-3xl text-lg">
                    If the national study's rate held here, about
                    <strong class="money">{{ Money::format($impact['recirculation_cents']) }}</strong>
                    of this spending would recirculate locally. We multiply the {{ Money::format($all['spent_cents']) }} spent since launch{{ $impact['refunded']['all_time'] > 0 ? ' (net of refunds)' : '' }} by
                    {{ round(100 * $source['independent_rate'], 1) }}%; the real share here could be higher or lower.
                </p>
            </section>
        @endif
    @endif
</div>
</x-app-shell>
