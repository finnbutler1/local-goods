{{-- Payroll numbers (ADR 0065): the person's number in the employer's own payroll system. Optional. --}}
<x-app-shell title="Payroll Numbers" active="payroll-tax" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-8">
    <header>
        <x-station-sign as="p">Employer · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Payroll Numbers</h1>
        <p class="page-lede">Add the number your payroll system uses for each person, so payroll can match them. It's optional.</p>
        <p class="mt-2 font-semibold">Never enter a Social Security number.</p>
        <p class="mt-2 text-muted">When someone leaves, their number stays until December 31 of the next year, for their W-2. Then we clear it. You can remove it sooner.</p>
        <p class="mt-2 text-muted">Zeros at the start stay in our file. Excel may drop them when it opens the file: in Excel, use Data, then From Text/CSV, and set that column to Text.</p>
        <p class="mt-2"><a href="{{ route('employer.payroll-tax') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to Payroll &amp; Tax</a></p>
    </header>
    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't change payroll numbers.</p>
    @endif
    @if ($people->total() === 0)
        <p class="text-muted">Nobody is on the roster yet.</p>
    @else
        <x-rtable label="Payroll numbers" sticky>
            <table data-rtable="stack" class="w-full text-left">
                <caption class="sr-only">Payroll numbers</caption>
                <thead><tr><th scope="col">Who</th><th scope="col">Works here</th><th scope="col">Payroll number</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @foreach ($people as $person)
                        <tr id="person-{{ $person->id }}" class="scroll-mt-24">
                            <td data-primary>{{ $person->publicLabel() }}</td>
                            <td data-label="Works here">{{ $person->hasLeft() ? 'Left on '.$person->left_at->timezone(config('fraud.timezone'))->format('F j, Y') : 'Yes' }}</td>
                            <td data-label="Payroll number" class="tabular">{{ $person->payroll_number ?? '—' }}</td>
                            <td data-label="">
                                @unless ($readOnly)
                                    <a href="{{ route('employer.payroll-tax.number', $person) }}" class="tap-target font-semibold text-primary underline underline-offset-4">{{ $person->payroll_number === null ? 'Add' : 'Change' }}<span class="sr-only"> the payroll number of {{ $person->publicLabel() }}</span></a>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
        {{ $people->links() }}
    @endif
</div>
</x-app-shell>
