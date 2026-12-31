{{-- One gift and its corrections for payroll (ADR 0065). Fixed choices, an amount and a day: nowhere to type a note. --}}
@php
    use App\Enums\Occasion;
    use App\Enums\PayrollCorrectionKind;
    use App\Enums\TaxCover;
    use App\Services\Payroll\PayrollPeriod;
    use App\Support\Confirmations;
    use App\Support\Money;
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $now = $tax->cover();
    $others = array_filter(TaxCover::cases(), fn ($c) => $c !== $now);
    $left = $tax->leftToRepayCents();
    $today = now()->setTimezone(config('fraud.timezone'))->format('Y-m-d');
@endphp
<x-app-shell title="Gift and Corrections" active="payroll-tax" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">Employer · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Gift and Corrections</h1>
        <p class="page-lede">{{ Money::format($gift->amount_cents) }} to {{ $gift->employee->publicLabel() }}, {{ $tax->givenOn()->format('F j, Y') }}, {{ lcfirst(($gift->occasion ?? Occasion::Monthly)->label()) }}.</p>
        <p class="mt-2">Who covers the tax now: <strong data-cover-now>{{ PayrollPeriod::coverText($now) }}</strong>.@if ($tax->isMistake()) <strong>Marked as given by mistake.</strong>@endif @if ($tax->repaidCents() > 0) <strong>{{ Money::format($tax->repaidCents()) }} repaid.</strong>@endif</p>
        <p class="mt-2 text-muted">Corrections are notes for payroll. They move no credits and change nothing you pay. Each gets today's date in the payroll file. Not tax advice.</p>
        <p class="mt-2"><a href="{{ route('employer.payroll-tax', ['from' => $tax->givenOn()->startOfMonth()->format('Y-m-d'), 'to' => $tax->givenOn()->endOfMonth()->format('Y-m-d')]) }}#gifts" class="tap-target font-semibold text-primary underline underline-offset-4">Back to Payroll &amp; Tax</a></p>
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't record corrections.</p>
    @else
        <div class="grid gap-6 lg:grid-cols-3">
            <x-card as="section" aria-labelledby="cover-heading" class="space-y-4">
                <h2 id="cover-heading" class="text-xl font-bold">{{ $now === null ? 'Choose who covers the tax' : 'Change who covers the tax' }}</h2>
                <p>Now: {{ $now?->label() ?? 'not recorded' }}.</p>
                <form method="POST" action="{{ route('employer.payroll-tax.corrections.store', $gift) }}" data-busy="Saving…" class="space-y-4">
                    @csrf
                    <x-request-key action="payroll-correction" />
                    <input type="hidden" name="kind" value="{{ PayrollCorrectionKind::CoverChanged->value }}">
                    <x-error-summary id="cover-error" :bag="PayrollCorrectionKind::CoverChanged->value" :fields="['new_cover' => ['New choice', 'new-cover']]" />
                    <fieldset id="new-cover" tabindex="-1" @if ($errors->getBag(PayrollCorrectionKind::CoverChanged->value)->any()) role="radiogroup" aria-invalid="true" aria-describedby="cover-error" @endif>
                        <legend class="font-semibold">Change it to</legend>
                        @foreach ($others as $cover)
                            <label class="flex min-h-11 items-center gap-2"><input type="radio" name="new_cover" value="{{ $cover->value }}" required class="size-5 shrink-0 accent-primary"> {{ $cover->label() }}</label>
                        @endforeach
                    </fieldset>
                    <x-button type="submit" variant="secondary">Save the choice</x-button>
                </form>
            </x-card>

            <x-card as="section" aria-labelledby="repaid-heading" class="space-y-4">
                <h2 id="repaid-heading" class="text-xl font-bold">They repaid you</h2>
                @if ($left === 0)
                    <p>All {{ Money::format($gift->amount_cents) }} is recorded as repaid.</p>
                @else
                    <p>Only for money the employee gave back to you outside Local Goods. Up to {{ Money::format($left) }}.</p>
                    <form method="POST" action="{{ route('employer.payroll-tax.corrections.store', $gift) }}" data-busy="Saving…" class="space-y-4">
                        @csrf
                        <x-request-key action="payroll-correction" />
                        <input type="hidden" name="kind" value="{{ PayrollCorrectionKind::Repaid->value }}">
                        @php $bag = $errors->getBag(PayrollCorrectionKind::Repaid->value); @endphp
                        <x-error-summary :bag="PayrollCorrectionKind::Repaid->value" :fields="['repaid_amount' => 'Amount', 'repaid_on' => 'Day']" />
                        <x-field name="repaid_amount" label="Amount, in dollars" :error="$bag->first('repaid_amount') ?: null">
                            <input id="repaid_amount" name="repaid_amount" type="text" inputmode="decimal" autocomplete="off" required value="{{ old('repaid_amount') }}" class="{{ $input }} tabular">
                        </x-field>
                        <x-field name="repaid_on" label="Day they repaid it" :error="$bag->first('repaid_on') ?: null">
                            <input id="repaid_on" name="repaid_on" type="date" required min="{{ $tax->givenOn()->format('Y-m-d') }}" max="{{ $today }}" value="{{ old('repaid_on') }}" class="{{ $input }}">
                        </x-field>
                        <x-button type="submit" variant="secondary">Record the repayment</x-button>
                    </form>
                @endif
            </x-card>

            <x-card as="section" aria-labelledby="mistake-heading" class="space-y-4">
                <h2 id="mistake-heading" class="text-xl font-bold">It was a mistake</h2>
                @if ($tax->isMistake())
                    <p>Already marked as given by mistake.</p>
                @else
                    <p>A gift can't be taken back: the employee keeps the credits. This only tells payroll it was a mistake.</p>
                    <form method="POST" action="{{ route('employer.payroll-tax.corrections.store', $gift) }}" data-busy="Saving…">
                        @csrf
                        <x-request-key action="payroll-correction" />
                        <input type="hidden" name="kind" value="{{ PayrollCorrectionKind::GivenByMistake->value }}">
                        <x-button type="submit" variant="secondary">Mark as given by mistake</x-button>
                    </form>
                @endif
            </x-card>
        </div>
    @endif

    <section aria-labelledby="history-heading" class="space-y-4">
        <h2 id="history-heading" class="text-2xl font-semibold text-primary">Everything recorded for this gift</h2>
        @if ($tax->corrections->isEmpty())
            <p class="text-muted">No corrections.</p>
        @else
            @php $active = $tax->active()->pluck('id')->flip(); @endphp
            <x-rtable label="Corrections to this gift">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Corrections to this gift, oldest first</caption>
                    <thead><tr><th scope="col">Correction</th><th scope="col">Recorded</th><th scope="col">Amount</th><th scope="col">Now</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($tax->corrections as $c)
                            <tr data-correction="{{ $c->kind->value }}">
                                <td data-primary>{{ PayrollPeriod::detail($c) }}</td>
                                <td data-label="Recorded">{{ $c->recordedOn()->format('M j, Y') }}</td>
                                <td data-label="Amount" class="tabular">{{ $c->amount_cents ? Money::format($c->amount_cents) : '—' }}</td>
                                <td data-label="Now">{{ $c->kind === PayrollCorrectionKind::Cancelled ? '—' : ($active->has($c->id) ? 'Counts' : 'Cancelled') }}</td>
                                <td data-label="">
                                    @if (! $readOnly && $tax->mayCancel($c))
                                        @php $ask = Confirmations::cancelPayrollCorrection($c); @endphp
                                        <form method="POST" action="{{ route('employer.payroll-tax.corrections.cancel', $c) }}" data-busy="Cancelling…" id="{{ $ask->formId() }}">
                                            @csrf
                                            <x-button type="submit" size="sm" variant="secondary" data-confirm="{{ $ask->dialogId() }}">Cancel this correction<span class="sr-only">: {{ PayrollPeriod::detail($c) }}, line {{ $loop->iteration }}</span></x-button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            @unless ($readOnly)
                @foreach ($tax->corrections->filter(fn ($c) => $tax->mayCancel($c)) as $c)
                    <x-confirm :confirmation="Confirmations::cancelPayrollCorrection($c)" />
                @endforeach
            @endunless
            <p class="text-sm text-muted">If the choice changed more than once, cancel the newest change first.</p>
        @endif
    </section>
</div>
</x-app-shell>
