{{-- Make an invite (ADR 0047 step 6). $action, $roster (rows without access),
     optional $employers (platform admin), $employer, $refusal (why not, or null). --}}
@php
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $inviteErrors = $errors->getBag('invite');
    $sandbox = \App\Services\Sandbox\Sandbox::active();
    $suggested = $sandbox ? 'new-person-'.(\App\Models\Invitation::count() + 1).'@sandbox.invalid' : '';
@endphp
<x-card as="section" aria-labelledby="invite-heading" id="invite">
    <h2 id="invite-heading" class="text-2xl font-semibold text-primary">Invite someone</h2>
    <p class="mt-2 text-muted">
        Make a link for one person and send it to them yourself. Nothing is emailed. The link works once, for the email you type, for {{ (int) config('invitations.days', 7) }} days.
    </p>
    @if ($refusal)
        <p class="ledger-note mt-4 text-sm" data-invite-refusal>{{ $refusal }}</p>
    @else
        <form method="POST" action="{{ $action }}" data-busy="Making the link…" class="mt-5 space-y-5">
            @csrf
            <x-request-key :action="$keyAction" />
            <x-error-summary bag="invite" :fields="['employer_id' => ['Employer', 'invite-employer'], 'role' => ['Role', 'invite-role'], 'email' => ['Email', 'invite-email'], 'employee_id' => ['Who on the roster', 'invite-employee']]" :others="true" />
            @isset($employers)
                <x-field name="employer_id" id="invite-employer" label="Employer" :error="$inviteErrors->first('employer_id') ?: null">
                    <select id="invite-employer" name="employer_id" class="{{ $input }}">
                        @foreach ($employers as $e)
                            <option value="{{ $e->id }}" @selected((int) old('employer_id', $employer?->id) === $e->id)>{{ $e->name }}</option>
                        @endforeach
                    </select>
                </x-field>
            @endisset
            <x-field name="role" id="invite-role" label="Role" :error="$inviteErrors->first('role') ?: null">
                <select id="invite-role" name="role" class="{{ $input }}">
                    <option value="employee" @selected(old('role', 'employee') === 'employee')>Employee (gets a wallet)</option>
                    <option value="employer_admin" @selected(old('role') === 'employer_admin')>HR admin (manages this employer)</option>
                </select>
            </x-field>
            <x-field name="email" id="invite-email" label="Their email" :hint="$sandbox ? 'In Try it yourself, invites go to made-up addresses ending in @sandbox.invalid.' : 'Only invite people you are allowed to add to your organization.'" :error="$inviteErrors->first('email') ?: null">
                <input id="invite-email" name="email" type="email" required maxlength="254" autocomplete="off" value="{{ old('email', $suggested) }}" class="{{ $input }}">
            </x-field>
            <x-field name="employee_id" id="invite-employee" label="Who on the roster (employees only)" hint="An employee invite is for one roster row. Add them to the roster first if they're not on it." :error="$inviteErrors->first('employee_id') ?: null">
                <select id="invite-employee" name="employee_id" class="{{ $input }}">
                    <option value="">Not for a roster row (HR admin)</option>
                    @foreach ($roster as $row)
                        <option value="{{ $row->id }}" @selected((int) old('employee_id') === $row->id)>{{ $row->publicLabel() }}</option>
                    @endforeach
                </select>
            </x-field>
            <x-button type="submit">Make invite link</x-button>
        </form>
    @endif
</x-card>
