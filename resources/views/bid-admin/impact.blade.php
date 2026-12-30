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
            the same definitions as the employer dashboards, though their pages update less often, to protect their people. Employees are counted, never named.
        </p>
        {{-- It names employers (ADR 0061, Finn's decision): the label prints too. --}}
        <div class="mt-4 max-w-[42rem] border-2 border-frame px-3 py-2 text-ink" data-staff-only>
            <p class="font-bold">For BID staff only</p>
            <p class="text-sm">This page names employers. To share results, use <a href="{{ route('bid-admin.reports') }}" class="font-semibold text-primary underline underline-offset-4">the BID's report</a>: it names no employer.</p>
        </div>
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
                {{ $impact['merchants_total'] }} {{ Str::plural('merchant', $impact['merchants_total']) }} taking sales so far.
            </p>
        </section>
    @else
        <section aria-labelledby="totals-heading">
            <h2 id="totals-heading" class="stop-subtitle text-2xl">{{ $monthName }} so far, and since launch</h2>

            @php
                $tooFew = fn (array $in) => $in['visits'] > 0 && $in['employees'] < \App\Services\Reports\SmallGroups::MINIMUM;
                $tiles = [
                    [
                        'label' => 'Spent at independent merchants',
                        'value' => $tooFew($month) ? 'Not shown' : Money::format($month['spent_cents']),
                        'unit' => $tooFew($month) ? 'too few people' : ($impact['refunded']['this_month'] > 0 ? 'net of refunds' : null),
                        'detail' => ($tooFew($all) ? 'too few people to show' : Money::format($all['spent_cents'])).' since launch'.($impact['refunded']['all_time'] > 0 ? ' (net of refunds)' : '').($impact['held_count'] > 0 ? ' · '.Money::format($impact['held_cents']).' more waiting for a person' : ''),
                        'how' => 'The total of cleared redemptions: each is one "merchant earned" entry in the ledger, written only when a redemption clears. Held and denied redemptions are left out. A payment counts on the day it cleared, in Washington, DC time, so a decision made today never changes a month that is over. A completed refund comes off in the month it completed; one still being processed isn\'t taken off yet. An employer\'s own page counts the same way but updates less often, so it can be behind this. "Waiting for a person" is everything that waits, however old.',
                        'night' => true,
                    ],
                    [
                        'label' => 'Merchants reached',
                        'value' => number_format($month['merchants']),
                        'detail' => $all['merchants'].' since launch · '.$impact['merchants_total'].' taking sales now',
                        'how' => 'Different merchants with at least one cleared payment. "Taking sales now" leaves out a merchant that is still setting up, suspended or closed.'.(\App\Support\HonestyLabels::demoForDistrict($district) ? ' All are fictional demo businesses, never the real candidates under eligibility review.' : ''),
                    ],
                    [
                        'label' => 'Employees who spent',
                        'value' => number_format($month['employees']),
                        'unit' => 'of '.$impact['enrolled'].' enrolled',
                        'detail' => $all['employees'].' since launch',
                        'how' => 'Employees with at least one cleared payment, counted only: this page never shows who. This month\'s number is "Employees who spent" from each employer dashboard, added up.',
                    ],
                    [
                        'label' => 'Employers whose staff spent',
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
                            <div class="h-[{{ max(2, (int) round(100 * $week['cents'] / $max)) }}%] w-full max-w-14 bg-primary transition-colors group-hover:bg-primary-hover group-data-open:bg-primary-hover"></div>
                            <div @class(['pointer-events-none absolute bottom-full z-10 mb-2 hidden w-max rounded-lg bg-night px-2.5 py-1.5 text-xs text-on-night group-hover:block group-data-open:block', 'left-0' => $loop->first, 'right-0' => $loop->last, 'left-1/2 -translate-x-1/2' => ! $loop->first && ! $loop->last])>
                                <span class="font-semibold">Week of {{ $week['start']->format('M j') }}</span><br>
                                @if ($week['enough']){{ Money::format($week['cents']) }}{{ $week['refunded_cents'] > 0 ? ' net of refunds' : '' }} · {{ $week['visits'] }} {{ Str::plural('payment', $week['visits']) }}@else Too few people to show @endif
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
                    @if ($weeks[count($weeks) - 1]['enough'])<span class="money">{{ Money::format($weeks[count($weeks) - 1]['cents']) }}</span> so far this week,@else Too few people this week to show,@endif
                    out of a peak of <span class="money">{{ Money::format($peak['cents']) }}</span> (week of {{ $peak['start']->format('M j') }}).
                </p>
            @endif

            <details class="mt-3 text-sm">
                <summary class="cursor-pointer font-semibold text-primary">Show as a table</summary>
                <table data-rtable="fit" class="mt-2 w-full text-left">
                    <caption class="sr-only">Cleared redemptions and dollars spent at independent merchants per week</caption>
                    <thead class="text-muted"><tr><th scope="col" class="py-1 font-semibold">Week of</th><th scope="col" class="py-1 text-right font-semibold">Payments</th><th scope="col" class="py-1 text-right font-semibold">Spent</th></tr></thead>
                    <tbody class="tabular divide-y divide-line/70">
                        @foreach ($weeks as $week)
                            <tr><th scope="row" class="py-1 font-normal">{{ $week['start']->format('M j') }}</th>@if ($week['enough'])<td class="py-1 text-right">{{ $week['visits'] }}</td><td class="py-1 text-right">{{ Money::format($week['cents']) }}@if ($week['refunded_cents'] > 0) <span class="text-muted">(net of {{ Money::format($week['refunded_cents']) }} refunded)</span>@endif</td>@else<td colspan="2" class="py-1 text-right text-muted">Too few people to show</td>@endif</tr>
                        @endforeach
                    </tbody>
                </table>
            </details>
            <details class="mt-2 text-sm">
                <summary class="cursor-pointer font-semibold text-primary">How we count this</summary>
                <p class="mt-1 text-muted">Payments by the week they cleared, in Washington, DC time, less refunds in the week they completed. A week with fewer than 5 people, or where one person is over half of it, is not shown; sometimes the next smallest week isn't either, so nobody can work it out.</p>
            </details>
        </section>

        <section aria-labelledby="employers-heading" class="rule-heavy">
            <h2 id="employers-heading" class="stop-subtitle">Employer engagement, {{ $monthName }} so far</h2>
            <p class="mt-1 text-sm text-muted">Counted the same way as on the employer's own page, which updates less often to protect its people. An employer with too few people who spent is not shown, to help keep each person's spending private.</p>

            <x-rtable class="mt-3" label="Employer engagement table">
                <table data-rtable="stack" class="w-full min-w-2xl text-left">
                    <caption class="sr-only">Each employer's engagement this month</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr>
                            <th scope="col" class="px-5 py-3 font-semibold">Employer</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Employees who spent</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Payments</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Local businesses used</th>
                            <th scope="col" class="px-5 py-3 text-right font-semibold">Spent through Local Goods</th>
                        </tr>
                    </thead>
                    <tbody class="tabular divide-y divide-line/70">
                        @foreach ($impact['employers'] as ['employer' => $employer, 'enrolled' => $enrolled, 'figures' => $m])
                            <tr>
                                <th scope="row" data-primary class="px-5 py-3 font-semibold">{{ $employer->name }}</th>
                                @if ($m === null)
                                    <td data-label="Employees who spent" colspan="4" class="px-5 py-3 text-right text-muted" data-too-few>None, or too few to show</td>
                                @else
                                    <td data-label="Employees who spent" class="px-5 py-3 text-right">{{ $m['employees'] }} of {{ $enrolled }} <span class="text-sm text-muted">({{ $enrolled === 0 ? 0 : (int) round(100 * $m['employees'] / $enrolled) }}%)</span></td>
                                    <td data-label="Payments" class="px-5 py-3 text-right">{{ $m['visits'] }}</td>
                                    <td data-label="Local businesses used" class="px-5 py-3 text-right">{{ $m['merchants'] }}</td>
                                    <td data-label="Spent through Local Goods" class="px-5 py-3 text-right">{{ Money::format($m['spent_cents']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            <details class="mt-2 text-sm">
                <summary class="cursor-pointer font-semibold text-primary">How we count this</summary>
                <p class="mt-1 text-muted">
                    The same definitions as the employer dashboard: employees with at least one payment cleared this month, out of those enrolled;
                    payments that cleared, in person and to go; different businesses paid;
                    and the total of cleared payments, less refunds completed this month.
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
