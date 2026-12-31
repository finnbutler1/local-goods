{{-- What a gift may cost with payroll tax, both ways side by side (ADR 0065). An estimate only: it changes nothing
     Local Goods charges. Employers only, never a building. resources/js/tax-estimate.js follows what HR types.
     $id, $mode (buy | individual | bulk | monthly), $amounts (cents, one per person); $choose (HR must pick one),
     $selected (a TaxCover value or null), $wrong (an error to tie to the choice), $everyone (bulk: how many). --}}
@php
    use App\Enums\TaxCover;
    use App\Services\Payroll\PayrollPeriod;
    use App\Support\Money;
    use App\Support\PayrollTax;
    $choose ??= false;
    $selected ??= null;
    $wrong ??= null;
    $everyone ??= 0;
    $rates = PayrollTax::rates();
    $normal = $over = [];
    foreach (TaxCover::cases() as $cover) {
        $normal[$cover->value] = PayrollTax::forEmployer($employer, $amounts, $cover);
        $over[$cover->value] = PayrollTax::forEmployer($employer, $amounts, $cover, null, true);
    }
    $limit = Money::format($rates['social_security_limit_cents']);
    $limit = str_replace('.00', '', $limit);
@endphp
<div data-tax-estimate="{{ json_encode(PayrollTax::forScript($employer)) }}" data-tax-mode="{{ $mode }}" data-tax-everyone="{{ $everyone }}" class="space-y-3">
    <fieldset id="{{ $id }}" tabindex="-1" @if ($wrong) role="radiogroup" aria-invalid="true" aria-describedby="{{ $wrong }}" @endif>
        <legend class="font-semibold">{{ $choose ? 'Who covers the employee\'s payroll tax?' : 'What it may cost with payroll tax' }}</legend>
        <p class="text-sm text-muted">
            <strong class="text-ink">{{ PayrollTax::NOTICE }}.</strong>
            {{ match ($mode) {
                'buy' => 'If you give all of this to employees. Buying alone adds no payroll tax. Nothing here changes what you pay now.',
                default => 'We record your choice for payroll. It changes nothing you pay Local Goods.',
            } }}
        </p>
        {{-- Side by side only when this box itself is wide enough, whatever the screen. --}}
        <div class="@container mt-2"><div class="grid gap-3 @lg:grid-cols-2" data-tax-ways>
            @foreach (TaxCover::cases() as $cover)
                @php $sum = $normal[$cover->value]; $one = $id.'-'.$cover->value; $gross = $cover === TaxCover::Employer; @endphp
                <div class="rounded-xl border-2 border-edge p-3 has-[:checked]:border-primary has-[:checked]:bg-band" data-tax-way="{{ $cover->value }}">
                    @if ($choose)
                        <label for="{{ $one }}" class="flex min-h-11 items-center gap-2 font-semibold">
                            <input id="{{ $one }}" type="radio" name="tax_cover" value="{{ $cover->value }}" required class="size-5 shrink-0 accent-primary" @checked($selected === $cover->value)>
                            <span>{{ $cover->label() }}</span>
                        </label>
                    @else
                        <p class="font-semibold">{{ $cover->label() }}</p>
                    @endif
                    <dl class="mt-2 space-y-1 text-sm">
                        <div class="flex justify-between gap-3"><dt>Credits</dt><dd class="tabular" data-tax="credits">{{ Money::format($sum['credits']) }}</dd></div>
                        @if ($gross)
                            <div class="flex justify-between gap-3"><dt>Extra pay that covers their tax</dt><dd class="tabular" data-tax="extra">{{ Money::format($sum['extra']) }}</dd></div>
                        @endif
                        <div class="flex justify-between gap-3"><dt>Your payroll tax</dt><dd class="tabular" data-tax="employer_tax">{{ Money::format($sum['employer_tax']) }}</dd></div>
                        <div class="flex justify-between gap-3 border-t-2 border-line pt-1 font-bold"><dt>Your total, about</dt><dd class="tabular" data-tax="total">{{ Money::format($sum['total']) }}</dd></div>
                    </dl>
                    <p class="mt-2 text-sm text-muted">
                        @if ($gross)
                            In payroll, {{ lcfirst(PayrollPeriod::GROSS_UP) }}
                            About <span class="tabular"><span data-tax="credits">{{ Money::format($sum['credits']) }}</span> + <span data-tax="extra">{{ Money::format($sum['extra']) }}</span> = <span data-tax="wages">{{ Money::format($sum['wages']) }}</span></span> in taxable wages, $0 in cash.
                        @else
                            About <span class="tabular" data-tax="employee_tax">{{ Money::format($sum['employee_tax']) }}</span> comes out of employees' regular pay.
                        @endif
                    </p>
                </div>
            @endforeach
        </div></div>
    </fieldset>
    <div class="space-y-1 text-sm text-muted" data-tax-notes>
        <p>
            It's less for anyone who has already earned over {{ $limit }} from you this year (the Social Security limit): for {{ $mode === 'individual' ? 'this gift' : 'the same amount' }}, about
            <span class="tabular" data-tax-over="employee">{{ Money::format($over['employee']['total']) }}</span>, or <span class="tabular" data-tax-over="employer">{{ Money::format($over['employer']['total']) }}</span> with gross-up.
            That gross-up figure is a little low for anyone paid over {{ str_replace('.00', '', Money::format($rates['extra_medicare_over_cents'])) }}, because of the extra {{ PayrollTax::percent($rates['extra_medicare_bps']) }} Medicare tax.
        </p>
        <p>
            Federal tax only{{ $employer->other_employer_tax_bps || $employer->other_employee_tax_bps ? ', plus your own rates' : '' }}. Not included: unemployment tax, DC Paid Family Leave and state income tax.
            <a href="{{ route('employer.payroll-tax') }}#rates" class="font-semibold text-primary underline underline-offset-4">Rates and sources</a>
        </p>
        @if ($old = PayrollTax::outOfDate())
            <p class="rounded-lg bg-hold-bg px-3 py-2 text-hold" data-tax-out-of-date>{{ $old }}</p>
        @endif
    </div>
</div>
