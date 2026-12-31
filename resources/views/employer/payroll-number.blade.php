{{-- One person's payroll number (ADR 0065). --}}
<x-app-shell title="Payroll Number" active="payroll-tax" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-8">
    <header>
        <x-station-sign as="p">Employer · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Payroll Number</h1>
        <p class="page-lede">{{ $employee->publicLabel() }}@if ($employee->hasLeft()), who left on {{ $employee->left_at->timezone(config('fraud.timezone'))->format('F j, Y') }}@endif.</p>
    </header>
    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't change payroll numbers.</p>
    @endif
    <form method="POST" action="{{ route('employer.payroll-tax.number.update', $employee) }}" data-busy="Saving…" class="max-w-xl space-y-4">
        @csrf
        <x-error-summary :fields="['payroll_number' => 'Payroll number']" />
        <fieldset @disabled($readOnly) class="space-y-4">
            <legend class="sr-only">Payroll number</legend>
            <x-field name="payroll_number" label="Number in your payroll system" hint="Up to 20 letters, digits or dashes. Leave it empty to remove it. Never a Social Security number.">
                <input id="payroll_number" name="payroll_number" type="text" autocomplete="off" maxlength="20" value="{{ old('payroll_number', $employee->payroll_number) }}" class="block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary tabular">
            </x-field>
            <x-button type="submit">Save</x-button>
        </fieldset>
    </form>
    <p><a href="{{ route('employer.payroll-tax.numbers') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to Payroll Numbers</a></p>
</div>
</x-app-shell>
