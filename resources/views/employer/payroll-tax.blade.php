{{-- Payroll & Tax (ADR 0065): gifts, an estimate, the payroll file, HR's own rates. Never what anyone spent or has left. --}}
@php
    use App\Enums\Occasion;
    use App\Services\Payroll\PayrollPeriod;
    use App\Support\Money;
    use App\Support\PayrollTax;
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline underline-offset-4';
    $between = $period->from->format('F j, Y').' to '.$period->to->format('F j, Y');
    $estimate = $summary['estimate'];
    $example = PayrollTax::estimate(5000, \App\Enums\TaxCover::Employer);   // federal rates only
    // Each gift is estimated with the rates of the year it was given in.
    $limits = collect($ratesByYear)->map(fn ($rates) => str_replace('.00', '', Money::format($rates['social_security_limit_cents'])).' in '.$rates['year'])->implode(', ');
    $own = fn (?int $bps) => $bps === null ? '' : rtrim(PayrollTax::percent($bps), '%');
@endphp
<x-app-shell title="Payroll & Tax" active="payroll-tax" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Employer · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Payroll &amp; Tax</h1>
        <p class="page-lede">What payroll needs to know about the credits you gave, and what they may cost with payroll tax.</p>
        <p class="mt-2"><strong>{{ PayrollTax::NOTICE }}.</strong> Local Goods never collects, holds, files or pays anyone's payroll tax. This is not DC sales tax, which shops charge.</p>
        <nav aria-label="Payroll and tax pages" class="mt-3 flex flex-wrap gap-x-5 gap-y-1">
            <a href="{{ route('employer.payroll-tax.year') }}" class="tap-target {{ $link }}">Year-end summary</a>
            <a href="{{ route('employer.payroll-tax.sheet') }}" class="tap-target {{ $link }}">Tax sheet for your accountant</a>
            <a href="{{ route('employer.payroll-tax.numbers') }}" class="tap-target {{ $link }}">Payroll numbers</a>
        </nav>
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here and download the file, but can't change anything.</p>
    @endif
    @if ($outOfDate)
        <p class="ledger-note text-hold" data-tax-out-of-date>{{ $outOfDate }}</p>
    @endif

    <section aria-labelledby="dont-pay-heading" class="max-w-3xl space-y-3 border-t-[3px] border-hold bg-hold-bg px-4 py-4 text-hold" data-dont-pay-again>
        <h2 id="dont-pay-heading" class="text-xl font-bold">Don't pay it twice</h2>
        <p class="font-semibold">{{ PayrollPeriod::DONT_PAY_AGAIN }}</p>
        <div data-gross-up>
            <p><strong>If you cover the tax (gross-up):</strong> {{ lcfirst(PayrollPeriod::GROSS_UP) }}</p>
            <p>For a $50 gift, about: <strong class="tabular">{{ Money::format($example['credits']) }} + {{ Money::format($example['extra']) }} = {{ Money::format($example['wages']) }}</strong> in taxable wages, and <strong>$0</strong> in cash to the employee.</p>
        </div>
    </section>

    <section id="period" aria-labelledby="period-heading" class="scroll-mt-24 space-y-5">
        <h2 id="period-heading" class="text-2xl font-semibold text-primary">Choose the days</h2>
        <p class="flex flex-wrap gap-x-5 gap-y-1">
            @foreach ($choices as $name => $range)
                <a href="{{ route('employer.payroll-tax', ['from' => $range[0], 'to' => $range[1]]) }}" class="tap-target {{ $link }}" @if ($range === $days) aria-current="true" @endif>{{ $name }}</a>
            @endforeach
        </p>
        <form method="GET" action="{{ route('employer.payroll-tax') }}" class="flex flex-wrap items-end gap-4">
            @if ($dayErrors !== [])
                <p class="basis-full rounded-lg bg-hold-bg px-3 py-2 font-semibold text-hold" role="alert">{{ implode(' ', $dayErrors) }} Showing this month.</p>
            @endif
            <x-field name="from" id="payroll-from" label="First day">
                <input id="payroll-from" name="from" type="date" required value="{{ $days[0] }}" class="{{ $input }}">
            </x-field>
            <x-field name="to" id="payroll-to" label="Last day">
                <input id="payroll-to" name="to" type="date" required value="{{ $days[1] }}" class="{{ $input }}">
            </x-field>
            <x-button type="submit" variant="secondary">Show these days</x-button>
        </form>
        <p class="text-sm text-muted">Both days are included, in Washington, DC time.</p>

        <x-card class="max-w-3xl space-y-4" data-payroll-summary>
            <h3 class="text-xl font-bold">{{ $between }}</h3>
            <dl class="space-y-2">
                <div class="flex justify-between gap-4"><dt>Credits given to {{ $summary['people'] === 1 ? '1 person' : $summary['people'].' people' }}</dt><dd class="money tabular font-bold">{{ Money::format($summary['cents']) }}</dd></div>
                <div class="flex justify-between gap-4 pl-4"><dt>Tax comes out of the employee's pay</dt><dd class="tabular">{{ Money::format($summary['by']['employee']) }}</dd></div>
                <div class="flex justify-between gap-4 pl-4"><dt>Employer covers the tax (gross-up)</dt><dd class="tabular">{{ Money::format($summary['by']['employer']) }}</dd></div>
                <div class="flex justify-between gap-4 pl-4"><dt>Not recorded</dt><dd class="tabular">{{ Money::format($summary['by']['none']) }}</dd></div>
                <div class="flex justify-between gap-4 border-t-2 border-line pt-2"><dt>Extra pay that covers employees' tax, about</dt><dd class="tabular">{{ Money::format($estimate['extra']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt>Your payroll tax, about</dt><dd class="tabular">{{ Money::format($estimate['employer_tax']) }}</dd></div>
                <div class="flex justify-between gap-4 font-bold"><dt>Credits and tax together, about</dt><dd class="tabular">{{ Money::format($estimate['total']) }}</dd></div>
            </dl>
            <p class="text-sm text-muted">{{ PayrollTax::NOTICE }}. With the choices as they are now.@if ($summary['by']['none'] > 0) Gifts marked "Not recorded" are left out of the estimate until you choose.@endif It assumes nobody has reached the Social Security limit ({{ $limits }}).</p>
        </x-card>
    </section>

    <section id="file" aria-labelledby="file-heading" class="max-w-3xl scroll-mt-24 space-y-3">
        <h2 id="file-heading" class="text-2xl font-semibold text-primary">The payroll file</h2>
        <p>A spreadsheet (CSV) for {{ $between }}: one row for each gift, and one for each correction you recorded in those days. It has no total rows, so nothing is counted twice.</p>
        @unless ($period->isOver())
            <p class="ledger-note text-sm" data-period-open><span class="font-semibold">These days aren't over yet.</span> A gift or correction made later today or later in the period isn't in the file until you download it again.</p>
        @endunless
        @if ($numbersMissing > 0)
            <p class="ledger-note text-sm">{{ $numbersMissing === 1 ? '1 person' : $numbersMissing.' people' }} in these days {{ $numbersMissing === 1 ? 'has' : 'have' }} no payroll number, so payroll has to match initials. <a href="{{ route('employer.payroll-tax.numbers') }}" class="{{ $link }}">Add payroll numbers</a></p>
        @endif
        <p><x-button :href="route('employer.payroll.csv', ['from' => $days[0], 'to' => $days[1]])" variant="accent" download>Download the payroll file (CSV)</x-button></p>
        <ul class="list-disc space-y-1 pl-5 text-sm text-muted">
            <li><strong class="text-ink">Excel may drop the zeros at the start of a payroll number</strong> (00123 becomes 123). Our file has them. In Excel, use Data, then From Text/CSV, and set that column to Text.</li>
            <li>Not made for or tested with any payroll service. Your payroll person can copy from it or match its columns.</li>
            <li>It has no tax estimates, so nobody adds the tax twice.</li>
            <li>Credits that came back to you from payments aren't in it. Your dashboard shows only their total for a month.</li>
        </ul>
    </section>

    <section id="gifts" aria-labelledby="gifts-heading" class="scroll-mt-24 space-y-4">
        <h2 id="gifts-heading" class="text-2xl font-semibold text-primary">Gifts in these days</h2>
        <p class="text-muted">Open a gift to change who covers the tax, or to record that it was a mistake or was repaid. A correction gets today's date, so files you already handed over don't change.</p>
        @if ($gifts->total() === 0)
            <p class="text-muted">No credits were given in these days.</p>
        @else
            <x-rtable label="Gifts in these days" sticky>
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Gifts, {{ $between }}</caption>
                    <thead><tr><th scope="col">Who</th><th scope="col">Given</th><th scope="col">Occasion</th><th scope="col">Credits</th><th scope="col">Who covers the tax</th><th scope="col">Corrections</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($gifts as $tax)
                            <tr data-gift>
                                <td data-primary>{{ $tax->gift->employee->publicLabel() }}@if ($tax->gift->employee->hasLeft()) <span class="text-sm text-muted">(left)</span>@endif</td>
                                <td data-label="Given">{{ $tax->givenOn()->format('M j, Y') }}</td>
                                <td data-label="Occasion">{{ ($tax->gift->occasion ?? Occasion::Monthly)->label() }}</td>
                                <td data-label="Credits" class="tabular">{{ Money::format($tax->gift->amount_cents) }}</td>
                                <td data-label="Who covers the tax">{{ PayrollPeriod::coverText($tax->cover()) }}</td>
                                <td data-label="Corrections">{{ $tax->active()->isEmpty() ? '—' : $tax->active()->map(fn ($c) => $c->kind->label())->unique()->implode(', ') }}</td>
                                <td data-label=""><a href="{{ route('employer.payroll-tax.gift', $tax->gift) }}" class="tap-target {{ $link }}">Open<span class="sr-only"> the gift to {{ $tax->gift->employee->publicLabel() }} on {{ $tax->givenOn()->format('F j') }}</span></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            {{ $gifts->links() }}
        @endif
    </section>

    <section id="corrections" aria-labelledby="corrections-heading" class="scroll-mt-24 space-y-4">
        <h2 id="corrections-heading" class="text-2xl font-semibold text-primary">Corrections recorded in these days</h2>
        @if ($corrections->total() === 0)
            <p class="text-muted">None.</p>
        @else
            <x-rtable label="Corrections recorded in these days">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Corrections recorded, {{ $between }}</caption>
                    <thead><tr><th scope="col">Who</th><th scope="col">Recorded</th><th scope="col">Correction</th><th scope="col">What payroll does</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($corrections as $c)
                            <tr data-correction="{{ $c->kind->value }}">
                                <td data-primary>{{ $c->gift->employee->publicLabel() }}</td>
                                <td data-label="Recorded">{{ $c->recordedOn()->format('M j, Y') }}</td>
                                <td data-label="Correction">{{ PayrollPeriod::detail($c) }}@if ($c->amount_cents) <span class="tabular">({{ Money::format($c->amount_cents) }})</span>@endif</td>
                                <td data-label="What payroll does">{{ PayrollPeriod::whatToDo($c) }}</td>
                                <td data-label=""><a href="{{ route('employer.payroll-tax.gift', $c->credit_allocation_id) }}" class="tap-target {{ $link }}">Open<span class="sr-only"> the gift to {{ $c->gift->employee->publicLabel() }}, correction {{ $loop->iteration }}</span></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            {{ $corrections->links() }}
        @endif
    </section>

    <section id="rates" aria-labelledby="rates-heading" class="max-w-3xl scroll-mt-24 space-y-5">
        <h2 id="rates-heading" class="text-2xl font-semibold text-primary">Rates and sources</h2>
        @foreach ($ratesByYear as $rates)
        <p data-rates-year="{{ $rates['year'] }}">Federal rates for {{ $rates['year'] }}, checked on {{ \Illuminate\Support\Carbon::parse($rates['checked_on'])->format('F j, Y') }}. For estimates only.@if (count($ratesByYear) > 1) Used for gifts given in {{ $rates['year'] }}.@endif</p>
        <dl class="space-y-2">
            <div class="flex justify-between gap-4"><dt>Social Security, you and the employee each</dt><dd class="tabular">{{ PayrollTax::percent($rates['social_security_bps']) }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Social Security stops above, each year</dt><dd class="tabular">{{ str_replace('.00', '', Money::format($rates['social_security_limit_cents'])) }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Medicare, you and the employee each</dt><dd class="tabular">{{ PayrollTax::percent($rates['medicare_bps']) }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Extra Medicare, employee only, above {{ str_replace('.00', '', Money::format($rates['extra_medicare_over_cents'])) }} (not in the estimates)</dt><dd class="tabular">{{ PayrollTax::percent($rates['extra_medicare_bps']) }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Federal income tax, the flat rate for extra pay (one allowed method)</dt><dd class="tabular">{{ PayrollTax::percent($rates['income_tax_bps']) }}</dd></div>
        </dl>
        <ul class="list-disc space-y-1 pl-5 text-sm">
            @foreach ($rates['sources'] as $source)
                <li><a href="{{ $source['url'] }}" class="{{ $link }}" rel="noopener">{{ $source['name'] }}</a></li>
            @endforeach
        </ul>
        @endforeach
        <p class="text-sm text-muted">We count credits as wages on the day you give them. That is our assumption: no accountant has confirmed it, so ask yours. Not included: federal and state unemployment tax, DC Paid Family Leave, state income tax, and the higher rate above $1 million of extra pay.</p>

        <form method="POST" action="{{ route('employer.payroll-tax.rates') }}" data-busy="Saving…" class="max-w-xl space-y-4">
            @csrf
            <x-error-summary bag="rates" :fields="['other_employer' => ['Another tax you pay', 'other_employer'], 'other_employee' => ['Another tax from pay', 'other_employee']]" />
            <fieldset @disabled($readOnly) class="space-y-4">
                <legend class="text-lg font-bold">Your own rates (optional)</legend>
                <x-field name="other_employer" label="Another tax you pay, in percent" hint="For example your state unemployment rate. Added to your payroll tax." :error="$errors->getBag('rates')->first('other_employer') ?: null">
                    <input id="other_employer" name="other_employer" type="text" inputmode="decimal" autocomplete="off" maxlength="5" value="{{ old('other_employer', $own($employer->other_employer_tax_bps)) }}" class="{{ $input }}">
                </x-field>
                <x-field name="other_employee" label="Another tax from the employee's pay, in percent" hint="For example state income tax. It makes the gross-up higher." :error="$errors->getBag('rates')->first('other_employee') ?: null">
                    <input id="other_employee" name="other_employee" type="text" inputmode="decimal" autocomplete="off" maxlength="5" value="{{ old('other_employee', $own($employer->other_employee_tax_bps)) }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit" variant="secondary">Save my rates</x-button>
            </fieldset>
        </form>
    </section>
</div>
</x-app-shell>
