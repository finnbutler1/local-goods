{{-- The year-end summary (ADR 0065): to compare with payroll's records, never the W-2 amount. Never what anyone spent or has left. --}}
@php
    use App\Services\Payroll\PayrollYear;
    use App\Support\Money;
    use App\Support\PayrollTax;
    $link = 'font-semibold text-primary underline underline-offset-4';
    $labels = ['credits' => 'Credits given', 'employee' => 'Tax from their pay', 'employer' => 'Employer covers the tax', 'none' => 'Not recorded', 'repaid' => 'Repaid in '.$summary->year, 'repaid_later' => 'Repaid later'];
@endphp
<x-app-shell title="Year-End Summary" active="payroll-tax" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">Employer · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Year-End Summary</h1>
        <p class="page-lede">The credits each person was given in {{ $summary->year }}, to check against payroll before W-2s go out.</p>
        <p class="mt-2"><strong>{{ PayrollTax::NOTICE }}.</strong> As it stands on {{ now()->setTimezone(config('fraud.timezone'))->format('F j, Y') }}.</p>
        <p class="mt-2 print-hide"><a href="{{ route('employer.payroll-tax') }}" class="tap-target {{ $link }}">Back to Payroll &amp; Tax</a></p>
    </header>

    <section aria-labelledby="not-w2-heading" class="max-w-3xl space-y-3 border-t-[3px] border-hold bg-hold-bg px-4 py-4 text-hold" data-not-the-w2>
        <h2 id="not-w2-heading" class="text-xl font-bold">This is not the W-2 amount</h2>
        <p>Payroll's own records are what count. With gross-up, wages are higher than the credits shown here, because payroll adds extra pay for the employee's taxes.</p>
    </section>

    @if (count($choices) > 1)
        <nav aria-label="Year" class="flex flex-wrap gap-x-5 gap-y-1 print-hide">
            @foreach ($choices as $choice)
                <a href="{{ route('employer.payroll-tax.year', ['year' => $choice]) }}" class="tap-target {{ $link }}" @if ($choice === $summary->year) aria-current="true" @endif>{{ $choice }}</a>
            @endforeach
        </nav>
    @endif

    <section aria-labelledby="total-heading" class="max-w-3xl space-y-4">
        <h2 id="total-heading" class="text-2xl font-semibold text-primary">Everyone, {{ $summary->year }}</h2>
        @unless ($summary->isOver())
            <p class="ledger-note text-sm" data-year-open><span class="font-semibold">{{ $summary->year }} isn't over yet.</span> Gifts given later this year aren't here yet.</p>
        @endunless
        <x-card data-year-totals>
            <dl class="space-y-2">
                <div class="flex justify-between gap-4"><dt>Credits given to {{ $rows->total() === 1 ? '1 person' : $rows->total().' people' }}</dt><dd class="money tabular font-bold">{{ Money::format($totals['credits']) }}</dd></div>
                <div class="flex justify-between gap-4 pl-4"><dt>Tax comes out of the employee's pay</dt><dd class="tabular">{{ Money::format($totals['employee']) }}</dd></div>
                <div class="flex justify-between gap-4 pl-4"><dt>Employer covers the tax (gross-up)</dt><dd class="tabular">{{ Money::format($totals['employer']) }}</dd></div>
                <div class="flex justify-between gap-4 pl-4"><dt>Not recorded</dt><dd class="tabular">{{ Money::format($totals['none']) }}</dd></div>
                <div class="flex justify-between gap-4 border-t-2 border-line pt-2"><dt>Repaid outside Local Goods in {{ $summary->year }}</dt><dd class="tabular">{{ Money::format($totals['repaid']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt>Repaid in a later year</dt><dd class="tabular">{{ Money::format($totals['repaid_later']) }}</dd></div>
            </dl>
        </x-card>
        <ul class="list-disc space-y-1 pl-5 text-sm text-muted">
            <li>Counted by the day each gift was given, in Washington, DC time. A gift given in {{ $summary->year }} and paid through payroll in {{ $summary->year + 1 }} may belong to another W-2: ask your accountant.</li>
            <li>Repayments aren't taken off the credits. A repayment in a later year can need a W-2c.</li>
            <li>A gift marked as a mistake still counts, because the employee keeps the credits. A changed choice never changes the credits total. A cancelled correction has no effect.</li>
            <li>People who have left are included.</li>
        </ul>
        <p class="print-hide"><x-button :href="route('employer.payroll-tax.year.csv', ['year' => $summary->year])" variant="accent" download>Download the summary (CSV)</x-button></p>
    </section>

    <section id="people" aria-labelledby="people-heading" class="scroll-mt-24 space-y-4">
        <h2 id="people-heading" class="text-2xl font-semibold text-primary">Person by person</h2>
        @if ($rows->total() === 0)
            <p class="text-muted">No credits were given in {{ $summary->year }}.</p>
        @else
            <x-rtable label="Year-end summary, person by person" sticky>
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Credits given in {{ $summary->year }}, person by person</caption>
                    <thead><tr><th scope="col" class="py-2 pr-6">Who</th><th scope="col" class="py-2 pr-4">Payroll number</th>@foreach ($labels as $label)<th scope="col" class="py-2 pr-4">{{ $label }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr data-year-person>
                                <td data-primary class="py-2 pr-6"><span class="whitespace-nowrap">{{ $row['person']->publicLabel() }}</span>@if ($row['person']->hasLeft()) <span class="text-sm text-muted">(left)</span>@endif</td>
                                <td data-label="Payroll number" class="tabular py-2 pr-4">{{ $row['person']->payroll_number ?? '—' }}</td>
                                @foreach ($labels as $key => $label)
                                    <td data-label="{{ $label }}" class="tabular py-2 pr-4">{{ Money::format($row['sums'][$key]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            {{ $rows->links() }}
        @endif
    </section>
</div>
</x-app-shell>
