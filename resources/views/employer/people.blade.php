{{-- People (ADR 0047 step 6): invite links, pending invites, who has access, and the roster.
     Employees are shown by initials and staff number only, never their name. --}}
@php
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    // Removing and revoking always work; adding waits for the employer terms (ADR 0047 step 8).
    $kind = $employer->organizationKind();
    $building = $employer->isBuilding();
    $peoplePage = $building ? 'Residents' : 'People';
    $mayAct = ! $readOnly && $ruleRefusal === null;
    $mayAdd = $mayAct && ! $termsPending;
@endphp
<x-app-shell :title="$peoplePage" active="people" :context="collect([$employer->name, $employer->district?->name])->filter()->implode(' · ')">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">{{ $employer->organizationKind()->label() }} · {{ $employer->name }}</x-station-sign>
        <h1 class="page-title">{{ $peoplePage }}</h1>
        <p class="page-lede">
            @if ($building)
            Invite residents and other building managers, see who has access, and mark who moved out.
            Residents appear by initials and a number, never by name. We never ask for a unit number, rent or income.
            @else
            Invite employees and other HR admins, see who has access, and keep your roster.
            Employees appear by initials and staff number, as everywhere else.
            @endif
        </p>
        @unless ($building)
        <p class="mt-2"><a href="{{ route('employer.groups') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Groups: different monthly amounts</a></p>
        @endunless
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't invite, revoke or remove anyone.</p>
    @endif

    @if ($termsPending)
        <p class="ledger-note text-sm" data-terms-pending-note>{{ \App\Services\Employers\EmployerTerms::message($employer) }} <a href="{{ route('employer.dashboard') }}#terms" class="font-semibold text-primary underline underline-offset-4">Go to the terms</a></p>
    @endif

    @if ($mayAct)
        @foreach ($moves as $move)
            <x-card as="section" aria-labelledby="move-{{ $move['change']->id }}" class="max-w-2xl space-y-3" data-move-question>
                <h2 id="move-{{ $move['change']->id }}" class="text-xl font-bold">Did {{ $move['employee']->publicLabel() }} {{ $building ? 'live here and move out' : 'work for you and leave' }}?</h2>
                <p>Someone says they are this person, can't log in any more, and asked Local Goods to move their sign-in to an address of their own. We check who they are ourselves. We only need to know if they {{ $building ? 'lived here and moved out' : 'worked for you and left' }}.</p>
                <div class="flex flex-wrap gap-3">
                    <form method="POST" action="{{ route('employer.sign-in-moves.confirm', $move['change']) }}" data-busy="Saving…">
                        @csrf
                        <x-button type="submit" variant="secondary">Yes, they {{ $building ? 'moved out' : 'left' }}<span class="sr-only">: {{ $move['employee']->publicLabel() }}</span></x-button>
                    </form>
                    <form method="POST" action="{{ route('employer.sign-in-moves.refuse', $move['change']) }}" data-busy="Saving…">
                        @csrf
                        <x-button type="submit" variant="secondary">No, that's not right<span class="sr-only">: {{ $move['employee']->publicLabel() }}</span></x-button>
                    </form>
                </div>
            </x-card>
        @endforeach
    @endif

    @include('invitations.partials.new-link')

    @unless ($readOnly)
        @include('invitations.partials.form', ['action' => route('employer.invitations.store'), 'keyAction' => 'employer-invite', 'roster' => $invitable, 'refusal' => $refusal])
    @endunless

    @include('invitations.partials.pending', ['revokeRoute' => 'employer.invitations.revoke', 'renewRoute' => 'employer.invitations.renew'])

    <section aria-labelledby="access-heading" id="with-access" class="space-y-4">
        <h2 id="access-heading" class="text-2xl font-semibold text-primary">People with access</h2>
        <p class="text-muted">Remove access only for a mistake: without it a person can't reach credits you already gave them. Inviting them again restores it. {{ $building ? 'If someone moved out, press “Moved out” on the list below instead.' : 'If someone left their job, press “They\'ve left” on the roster instead.' }}</p>
        @if ($members->isEmpty())
            <p class="text-muted">Nobody has access yet.</p>
        @else
            <x-rtable label="People with access">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">People with access</caption>
                    <thead><tr><th scope="col">Who</th><th scope="col">Role</th><th scope="col">Since</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($members as $row)
                            <tr data-member>
                                <td data-primary>{{ $row['label'] }}@if ($row['you']) <span class="text-muted">(you)</span>@endif</td>
                                <td data-label="Role">{{ $row['membership']->role === \App\Enums\Role::EmployerAdmin ? ucfirst($kind->manager()) : ucfirst($kind->person()) }}</td>
                                <td data-label="Since">{{ $row['membership']->created_at?->timezone('America/New_York')->format('M j, Y') ?? '—' }}</td>
                                <td data-label="">
                                    @if ($mayAct)
                                        <a href="{{ route($employer->organizationKind()->page('employer.memberships.edit'), $row['membership']) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Remove access<span class="sr-only"> for {{ $row['label'] }}</span></a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>

    <section aria-labelledby="roster-heading" id="roster" class="space-y-4">
        <h2 id="roster-heading" class="text-2xl font-semibold text-primary">{{ $building ? 'All residents' : 'Roster' }}</h2>
        <p class="text-muted">
            @if ($building)
            Everyone you can give credits to, with or without a login.
            You can fix a name or remove someone only while they have no login, no pending invite and no credits or other history.
            When someone moves out, press “Moved out”: new credits stop, and they keep what they have.
            @else
            Everyone your program covers, with or without a login. The staff number (#014) is how payroll and reports name them.
            You can fix a name or remove someone only while they have no login, no pending invite and no credits or other history.
            When someone leaves, press “They've left”: new credits stop, and they keep what they have.
            @endif
        </p>
        @if ($mayAdd)
            <form method="POST" action="{{ route('employer.roster.store') }}" data-busy="Adding…" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                @csrf
                <x-request-key action="roster" />
                <x-error-summary bag="roster" :fields="['display_name' => ['Name', 'roster-name']]" />
                <x-field name="display_name" id="roster-name" :label="$building ? 'Add a resident' : 'Add someone to the roster'" :hint="$building ? 'Their name. Other people see only their initials.' : 'Their name, as your HR records have it. Others see only their initials.'" :error="$errors->getBag('roster')->first('display_name') ?: null" class="grow">
                    <input id="roster-name" name="display_name" type="text" required minlength="2" maxlength="80" autocomplete="off" value="" class="{{ $input }}">
                </x-field>
                <x-button type="submit">{{ $building ? 'Add resident' : 'Add to roster' }}</x-button>
            </form>
            <p><a href="{{ route($employer->organizationKind()->page('employer.upload')) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Add many people from a file</a></p>
        @endif
        @if ($roster->isEmpty())
            <p class="text-muted">{{ $building ? 'No residents yet.' : 'Nobody is on the roster yet.' }}</p>
        @else
            <x-rtable :label="$building ? 'All residents' : 'Roster'" sticky>
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">{{ $building ? 'All residents' : 'Roster' }}</caption>
                    <thead><tr><th scope="col">Who</th><th scope="col">{{ $building ? 'Lives here' : 'Works here' }}</th><th scope="col">Login</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($roster as $employee)
                            <tr data-roster-row id="roster-{{ $employee->id }}" class="scroll-mt-24">
                                <td data-primary>{{ $employee->publicLabel() }}</td>
                                <td data-label="{{ $building ? 'Lives here' : 'Works here' }}">{{ $employee->hasLeft() ? ($building ? 'Moved out ' : 'Left on ').$employee->left_at->timezone('America/New_York')->format('F j, Y') : 'Yes' }}</td>
                                <td data-label="Login">{{ $employee->user_id ? 'Has a login' : ($pendingFor->has($employee->id) ? 'Invite pending' : 'No login yet') }}</td>
                                <td data-label="">
                                    @if ($employee->hasLeft() && $mayAdd)
                                        <form method="POST" action="{{ route('employer.roster.back', $employee) }}" data-busy="Saving…" class="print-hide">
                                            @csrf
                                            <x-button type="submit" size="sm" variant="secondary">{{ $building ? 'Moved back' : 'They\'re back' }}<span class="sr-only">: {{ $employee->publicLabel() }}</span></x-button>
                                        </form>
                                    @elseif (! $employee->hasLeft() && $mayAct && $employee->user_id !== auth()->id())
                                        @php $left = \App\Support\Confirmations::employeeLeft($employee); @endphp
                                        <form method="POST" action="{{ route('employer.roster.left', $employee) }}" data-busy="Saving…" id="{{ $left->formId() }}" class="print-hide">
                                            @csrf
                                            <x-button type="submit" size="sm" variant="secondary" data-confirm="{{ $left->dialogId() }}">{{ $building ? 'Moved out' : 'They\'ve left' }}<span class="sr-only">: {{ $employee->publicLabel() }}</span></x-button>
                                        </form>
                                    @endif
                                    @if ($mayAct && $editable->has($employee->id))
                                        @php $remove = \App\Support\Confirmations::removeRosterRow($employee); @endphp
                                        <details class="print-hide">
                                            <summary class="tap-target cursor-pointer font-semibold text-primary">Change<span class="sr-only"> {{ $employee->publicLabel() }}</span></summary>
                                            @if ($mayAdd)
                                            <form method="POST" action="{{ route('employer.roster.update', $employee) }}" data-busy="Saving…" class="mt-3 space-y-3">
                                                @csrf
                                                <x-error-summary :bag="'rename'.$employee->id" :fields="['display_name' => ['New name', 'rename-'.$employee->id]]" />
                                                <x-field name="display_name" id="rename-{{ $employee->id }}" label="New name" :error="$errors->getBag('rename'.$employee->id)->first('display_name') ?: null">
                                                    <input id="rename-{{ $employee->id }}" name="display_name" type="text" required minlength="2" maxlength="80" autocomplete="off" value="" class="{{ $input }}">
                                                </x-field>
                                                <x-button type="submit" size="sm">Save name</x-button>
                                            </form>
                                            @endif
                                            <form method="POST" action="{{ route('employer.roster.destroy', $employee) }}" data-busy="Removing…" id="{{ $remove->formId() }}" class="mt-3">
                                                @csrf
                                                <x-button type="submit" size="sm" variant="secondary" data-confirm="{{ $remove->dialogId() }}">{{ $building ? 'Remove from the list' : 'Remove from roster' }}</x-button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            @if ($mayAct)
                @foreach ($roster as $employee)
                    @if (! $employee->hasLeft() && $employee->user_id !== auth()->id())
                        <x-confirm :confirmation="\App\Support\Confirmations::employeeLeft($employee)" />
                    @endif
                    @if ($editable->has($employee->id))
                        <x-confirm :confirmation="\App\Support\Confirmations::removeRosterRow($employee)" />
                    @endif
                @endforeach
            @endif
        @endif
    </section>

    <p><a href="{{ route('employer.dashboard') }}" class="tap-target font-semibold text-primary underline underline-offset-4">{{ $building ? 'Back to building home' : 'Back to the employer dashboard' }}</a></p>
</div>
</x-app-shell>
