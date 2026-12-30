{{-- Add many people from a file (ADR 0061): check, add, invite: three presses. The file is never kept;
     the rows that passed travel in one encrypted field. Rows are named by number and initials only. --}}
@php
    use App\Models\User;
    use App\Services\Roster\ListFile;
    use App\Services\Roster\ListInvites;
    use App\Services\Roster\ListUpload;
    $link = 'tap-target font-semibold text-primary underline underline-offset-4';
    $mayAdd = ! $readOnly && $refusal === null && ! $termsPending;
    $check = route($employer->isBuilding() ? 'building.upload.check' : 'employer.upload.check');
@endphp
<x-app-shell title="Add People from a File" active="people" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">{{ $employer->organizationKind()->label() }} · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">Add People from a File</h1>
        <p class="page-lede">Upload a CSV file, check every row, then add the people you tick. Nothing is saved until you do.</p>
        <p class="mt-2 flex flex-wrap gap-x-6 gap-y-2">
            <a href="{{ route($employer->organizationKind()->page('employer.people')) }}" class="{{ $link }}">Back to {{ $employer->isBuilding() ? 'Residents' : 'People' }}</a>
        </p>
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't add anyone.</p>
    @elseif ($refusal)
        <p class="ledger-note text-sm">{{ $refusal }}</p>
    @elseif ($termsPending)
        <p class="ledger-note text-sm" data-terms-pending-note>{{ \App\Services\Employers\EmployerTerms::message($employer) }} <a href="{{ route('employer.dashboard') }}#terms" class="font-semibold text-primary underline underline-offset-4">Go to the terms</a></p>
    @endif

    @if ($checked !== null)
        @php
            $rows = collect($checked);
            $ready = $rows->where('status', ListUpload::READY)->count();
            $look = $rows->where('status', ListUpload::LOOK)->count();
            $problems = $rows->where('status', ListUpload::ERROR)->count();
        @endphp
        <section aria-labelledby="checked-heading" class="space-y-4" data-checked>
            <h2 id="checked-heading" class="text-2xl font-semibold text-primary">Check the list</h2>
            <p role="status"><strong>{{ $ready }} ready</strong>, {{ $look }} to look at, {{ $problems }} with a problem. Nothing is saved yet.</p>
            @if ($notRead > 0)
                <p class="text-muted">{{ $notRead === 1 ? '1 other column was' : $notRead.' other columns were' }} not read and {{ $notRead === 1 ? 'is' : 'are' }} not kept.</p>
            @endif
            <form method="POST" action="{{ route('employer.upload.store') }}" data-busy="Adding…" class="space-y-6">
                @csrf
                <x-request-key action="employee-list" />
                <input type="hidden" name="list" value="{{ $list }}" autocomplete="off">
                <x-rtable label="Rows in your file" sticky>
                    <table data-rtable="stack" class="w-full text-left">
                        <caption class="sr-only">Rows in your file</caption>
                        <thead><tr><th scope="col">Row</th><th scope="col">Email</th>@unless ($employer->isBuilding())<th scope="col">Group</th>@endunless<th scope="col">Note</th></tr></thead>
                        <tbody>
                            @foreach ($checked as $row)
                                <tr data-upload-row="{{ $row['status'] }}">
                                    <td data-primary>
                                        @if ($row['status'] === ListUpload::ERROR)
                                            <span class="flex min-h-11 items-center">Row {{ $row['row'] }}</span>
                                        @else
                                            <label class="flex min-h-11 items-center gap-3">
                                                <input type="checkbox" name="rows[]" value="{{ $row['row'] }}" class="size-5 accent-primary" @checked($row['status'] === ListUpload::READY)>
                                                <span>Row {{ $row['row'] }}: {{ User::initialsOf($row['name']) }}</span>
                                            </label>
                                        @endif
                                    </td>
                                    <td data-label="Email">{{ $row['email'] === '' ? 'None' : 'Yes' }}</td>
                                    @unless ($employer->isBuilding())
                                    <td data-label="Group">{{ $row['status'] === ListUpload::ERROR || $row['group'] === '' ? '—' : $row['group'] }}</td>
                                    @endunless
                                    <td data-label="Note">
                                        @if ($row['status'] === ListUpload::READY)
                                            Ready
                                        @else
                                            <x-badge tone="hold" :wrap="true">{{ $row['status'] === ListUpload::ERROR ? 'Problem' : 'Look' }}</x-badge> {{ $row['why'] }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-rtable>
                @if ($ready + $look > 0)
                    <div class="space-y-2">
                        <x-button type="submit" variant="accent" class="max-sm:w-full">Add the people ticked</x-button>
                        <p class="text-sm text-muted">Everyone ticked is added at once, or nobody is. Nobody is invited or given credits by this. This list works for {{ ListUpload::MINUTES }} minutes.</p>
                    </div>
                @endif
            </form>
        </section>
    @endif

    <section aria-labelledby="file-heading" class="max-w-2xl space-y-4">
        <h2 id="file-heading" class="text-2xl font-semibold text-primary">{{ $checked === null ? 'Choose your file' : 'Choose another file' }}</h2>
        <ul class="list-disc space-y-1 pl-6">
            @if ($employer->isBuilding())
            <li>The first row names the columns: <strong>name</strong> and <strong>email</strong>. Only name is needed.</li>
            @else
            <li>The first row names the columns: <strong>name</strong>, <strong>work email</strong>, <strong>group</strong>. Only name is needed.</li>
            <li>A group must be one of <a href="{{ route('employer.groups') }}" class="font-semibold text-primary underline underline-offset-4">your groups</a>. Leave it empty for the standard amount.</li>
            @endif
            <li>Up to {{ ListFile::MOST_ROWS }} people and 256 KB a file.</li>
            <li>Leave out {{ $employer->isBuilding() ? 'unit numbers, rent, income, birthdays and ID numbers' : 'birthdays, home addresses, pay and ID numbers' }}. We don't need them, and we don't read other columns.</li>
        </ul>
        <p class="text-muted">We read the file once and don't keep it. @if ($emailOn) {{ $employer->isBuilding() ? 'An' : 'A work' }} email is kept only until you send that person's invite, and at most {{ config('retention.invite_email_days') }} days. @else Email is off here, so the {{ $employer->isBuilding() ? '' : 'work ' }}emails are checked but not kept. @endif</p>
        <p><a href="{{ route($employer->organizationKind()->page('employer.upload.sample')) }}" class="{{ $link }}">Download a sample file</a></p>
        @if ($mayAdd)
            <form method="POST" action="{{ $check }}" enctype="multipart/form-data" data-busy="Checking…" class="space-y-4">
                @csrf
                <x-error-summary :fields="['file' => ['CSV file', 'list-file']]" />
                <x-field name="file" id="list-file" label="CSV file" hint="In Excel or Google Sheets, save or download the sheet as CSV.">
                    <input id="list-file" name="file" type="file" accept=".csv,text/csv" required data-most-bytes="{{ ListFile::MOST_BYTES }}" data-too-big="{{ ListFile::TOO_BIG }}" class="block min-h-11 w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary">
                </x-field>
                <x-button type="submit">Check the file</x-button>
            </form>
        @endif
    </section>

    @if ($waiting > 0 && $emailOn)
        <section id="invites" aria-labelledby="invites-heading" class="max-w-2xl scroll-mt-24 space-y-3">
            <h2 id="invites-heading" class="text-2xl font-semibold text-primary">Send invites</h2>
            <p>{{ $waiting === 1 ? '1 person you added from a file has' : $waiting.' people you added from a file have' }} an email and no invite yet.</p>
            @if ($mayAdd)
                <form method="POST" action="{{ route('employer.upload.invites') }}" data-busy="Sending…">
                    @csrf
                    <x-button type="submit" variant="secondary">{{ $waiting > ListInvites::AT_ONCE ? 'Send the next '.ListInvites::AT_ONCE : 'Send '.($waiting === 1 ? '1 invite' : $waiting.' invites') }}</x-button>
                </form>
            @endif
        </section>
    @endif
</div>
</x-app-shell>
