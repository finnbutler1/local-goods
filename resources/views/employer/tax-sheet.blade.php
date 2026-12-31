{{-- One page for the employer's accountant (ADR 0065): how the credits work, how to enter them, and what nobody has confirmed.
     Prints on one page (payroll-tax.spec.mjs). No person's name, number or amount is on it. --}}
@php
    use App\Enums\TaxCover;
    use App\Services\Payroll\PayrollPeriod;
    use App\Support\HonestyLabels;
    use App\Support\Money;
    use App\Support\PayrollTax;
    $pay = PayrollTax::estimate(5000, TaxCover::Employee);
    $gross = PayrollTax::estimate(5000, TaxCover::Employer);
    $whole = fn (int $cents) => str_replace('.00', '', Money::format($cents));
@endphp
<x-app-shell title="Tax Sheet" active="payroll-tax" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')" :print-notice="! HonestyLabels::demoForDistrict($employer->district)">
<div class="mx-auto mb-8 max-w-3xl space-y-4 print-hide">
    <h1 class="page-title">Tax Sheet</h1>
    <p class="page-lede">One page to give your accountant or payroll service.</p>
    <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
        <x-button data-print>Print or save as PDF</x-button>
        <a href="{{ route('employer.payroll-tax') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to Payroll &amp; Tax</a>
    </div>
</div>

<article class="report tax-sheet mx-auto max-w-3xl space-y-5 text-sm" aria-labelledby="sheet-title" data-tax-sheet @if (HonestyLabels::demoForDistrict($employer->district)) data-one-notice @endif>
    <header>
        <h2 id="sheet-title" class="report-title text-2xl font-bold tracking-tight text-ink">Local Goods credits and payroll tax</h2>
        <p class="mt-2"><strong>{{ PayrollTax::NOTICE }}.</strong> For {{ $employer->name }}, {{ now()->setTimezone(config('fraud.timezone'))->format('F j, Y') }}. Local Goods never collects, holds, files or pays payroll tax.</p>
        <p class="mt-2 inline-block border border-frame px-2 py-1 font-semibold" data-sheet-honesty>{{ HonestyLabels::reportNotice($employer->district) }}</p>
        @if ($outOfDate)<p class="mt-2 font-semibold" data-tax-out-of-date>{{ $outOfDate }}</p>@endif
    </header>
    <section aria-labelledby="how-heading">
        <h3 id="how-heading" class="text-lg font-bold">How the credits work</h3>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            <li>The employer buys credits, then gives them to employees. Employees can spend them only at approved independent shops and services in one Washington, DC district. They can't turn them into cash.</li>
            <li>A gift can't be taken back, and someone who leaves keeps their credits. The credits have no expiry date today.</li>
            <li>DC sales tax on what an employee buys is separate. The shop charges and files it.</li>
        </ul>
    </section>
    <section aria-labelledby="enter-heading">
        <h3 id="enter-heading" class="text-lg font-bold">What we tell payroll</h3>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            <li><strong>Every gift:</strong> {{ PayrollPeriod::DONT_PAY_AGAIN }}</li>
            <li><strong>If the employer covers the tax (gross-up):</strong> {{ lcfirst(PayrollPeriod::GROSS_UP) }}</li>
        </ul>
        <table data-rtable="fit" class="mt-3 w-full text-left">
            <caption class="text-left font-semibold">A $50 gift, federal tax only, about</caption>
            <thead><tr class="border-b border-frame"><th scope="col" class="py-1 pr-2">&nbsp;<span class="sr-only">What</span></th><th scope="col" class="py-1 pr-2">Tax from pay</th><th scope="col" class="py-1">Gross-up</th></tr></thead>
            <tbody>
                @foreach (['Credits, already given' => 'credits', 'Extra pay, for taxes' => 'extra', 'Taxable wages' => 'wages', 'Taken from regular pay' => 'employee_tax', 'Employer\'s payroll tax' => 'employer_tax', 'Employer\'s total' => 'total'] as $label => $key)
                    <tr class="border-b border-line"><th scope="row" class="py-1 pr-2 font-normal">{{ $label }}</th><td class="tabular py-1 pr-2">{{ Money::format($pay[$key]) }}</td><td class="tabular py-1">{{ Money::format($gross[$key]) }}</td></tr>
                @endforeach
                <tr><th scope="row" class="py-1 pr-2 font-normal">Paid to the employee in cash</th><td class="tabular py-1 pr-2">$0</td><td class="tabular py-1">$0</td></tr>
            </tbody>
        </table>
        <p class="mt-2">{{ $rates['year'] }} federal rates, checked {{ \Illuminate\Support\Carbon::parse($rates['checked_on'])->format('F j, Y') }}: Social Security {{ PayrollTax::percent($rates['social_security_bps']) }} each, up to {{ $whole($rates['social_security_limit_cents']) }} a year; Medicare {{ PayrollTax::percent($rates['medicare_bps']) }} each; income tax at the flat {{ PayrollTax::percent($rates['income_tax_bps']) }} for extra pay, one of the allowed methods. The gross-up divides by 1 less the employee's rates (IRS Publication 15-A). Not included: unemployment tax, DC Paid Family Leave, state income tax, and the extra {{ PayrollTax::percent($rates['extra_medicare_bps']) }} Medicare tax above {{ $whole($rates['extra_medicare_over_cents']) }}.</p>
    </section>
    <section aria-labelledby="record-heading">
        <h3 id="record-heading" class="text-lg font-bold">What we record</h3>
        <p class="mt-1">Each gift: the day, the amount, the occasion and who covers the tax. Corrections are dated the day they are recorded: a changed choice, a mistake, or a repayment made outside Local Goods. We never ask for Social Security numbers, salaries, tax forms or bank details. The employer never sees what anyone spent.</p>
    </section>
    <section aria-labelledby="questions-heading">
        <h3 id="questions-heading" class="text-lg font-bold">Questions for you: no accountant has confirmed these yet</h3>
        <ol class="mt-1 list-decimal space-y-1 pl-5" data-questions>
            <li>Are credits wages when they are given, or when they are spent? <strong>We count them when given.</strong></li>
            <li>Are they a cash equivalent? IRS Publication 15-B names gift cards, not credits like these.</li>
            <li>How should payroll enter credits already given, and the extra pay in a gross-up?</li>
            <li>If a gift is given in late December and goes through payroll in January, which year's W-2 is it on?</li>
            <li>What if there isn't enough regular pay to take the tax from, or the person has left?</li>
            <li>What if credits come back to the employer after a payment isn't approved, or are never spent?</li>
            <li>When can the employer deduct the cost: when it buys credits, or when it gives them?</li>
            <li>Which DC, Maryland and Virginia taxes apply?</li>
        </ol>
    </section>
</article>
</x-app-shell>
