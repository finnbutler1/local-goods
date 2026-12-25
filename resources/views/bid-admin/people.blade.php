{{-- District People (ADR 0047 step 7): invite an employer's HR admin or a merchant's login,
     pending invites, who has access in the district, and removing it. People appear by
     initials only; organizations by name. No employer is created here (self sign-up, step 8). --}}
@php
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $mayAct = ! $readOnly && $refusal === null;
    $inviteErrors = $errors->getBag('invite');
    $sandbox = \App\Services\Sandbox\Sandbox::active();
    $suggested = $sandbox ? 'new-person-'.(\App\Models\Invitation::count() + 1).'@sandbox.invalid' : '';
    $roleLabel = fn (\App\Enums\Role $role) => match ($role) {
        \App\Enums\Role::BidAdmin => 'BID admin',
        \App\Enums\Role::EmployerAdmin => 'HR admin',
        \App\Enums\Role::Merchant => 'Merchant login',
        default => $role->label(),
    };
@endphp
<x-app-shell title="District People" active="district-people" :context="$district->bid ? $district->bid->name.' · '.$district->bid->city : $district->name">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">District · {{ $district->name }}</x-station-sign>
        <h1 class="page-title">District People</h1>
        <x-viewing-district />
        <p class="page-lede">
            Invite an HR admin for an employer in the district, or the login for one of its merchants, and see who has access.
            People appear by initials only. Employers already in the program are listed; new employers join through sign-up later.
        </p>
    </header>

    @if ($readOnly)
        <p class="ledger-note text-sm"><span class="font-semibold">Read-only view.</span> Judges can look here but can't invite, revoke or remove anyone.</p>
    @endif

    @include('invitations.partials.new-link')

    @unless ($readOnly)
        <x-card as="section" aria-labelledby="invite-heading" id="invite">
            <h2 id="invite-heading" class="text-2xl font-semibold text-primary">Invite someone</h2>
            <p class="mt-2 text-muted">
                Make a link for one person and send it to them yourself. Nothing is emailed. The link works once, for the email you type, for {{ (int) config('invitations.days', 7) }} days.
            </p>
            @if ($refusal)
                <p class="ledger-note mt-4 text-sm" data-invite-refusal>{{ $refusal }}</p>
            @else
                <form method="POST" action="{{ route('bid-admin.invitations.store') }}" data-busy="Making the link…" class="mt-5 space-y-5">
                    @csrf
                    <x-request-key action="bid-invite" />
                    <x-error-summary bag="invite" :fields="['kind' => ['Who for', 'invite-kind-employer'], 'employer_id' => ['Employer', 'invite-employer'], 'merchant_id' => ['Merchant', 'invite-merchant'], 'email' => ['Email', 'invite-email']]" :others="true" />
                    <fieldset class="space-y-2">
                        <legend class="font-semibold">Who is it for?</legend>
                        <label class="flex items-center gap-3">
                            <input type="radio" id="invite-kind-employer" name="kind" value="employer_admin" @checked(old('kind', 'employer_admin') === 'employer_admin') @disabled($employers->isEmpty())>
                            <span>An HR admin at an employer</span>
                        </label>
                        <label class="flex items-center gap-3">
                            <input type="radio" id="invite-kind-merchant" name="kind" value="merchant" @checked(old('kind') === 'merchant') @disabled($shops->isEmpty())>
                            <span>The login for a merchant</span>
                        </label>
                    </fieldset>
                    <x-field name="employer_id" id="invite-employer" label="Employer (for an HR admin)" :error="$inviteErrors->first('employer_id') ?: null">
                        <select id="invite-employer" name="employer_id" class="{{ $input }}">
                            @forelse ($employers as $e)
                                <option value="{{ $e->id }}" @selected((int) old('employer_id') === $e->id)>{{ $e->name }}</option>
                            @empty
                                <option value="">No employers in this district yet</option>
                            @endforelse
                        </select>
                    </x-field>
                    <x-field name="merchant_id" id="invite-merchant" label="Merchant (for a merchant login)" hint="Approved, live merchants without a login. A shop has one login." :error="$inviteErrors->first('merchant_id') ?: null">
                        <select id="invite-merchant" name="merchant_id" class="{{ $input }}">
                            @forelse ($shops as $m)
                                <option value="{{ $m->id }}" @selected((int) old('merchant_id') === $m->id)>{{ $m->name }}</option>
                            @empty
                                <option value="">Every live merchant already has a login</option>
                            @endforelse
                        </select>
                    </x-field>
                    <x-field name="email" id="invite-email" label="Their email" :hint="$sandbox ? 'In Try it yourself, invites go to made-up addresses ending in @sandbox.invalid.' : 'Only invite people you are allowed to add to this organization.'" :error="$inviteErrors->first('email') ?: null">
                        <input id="invite-email" name="email" type="email" required maxlength="254" autocomplete="off" value="{{ old('email', $suggested) }}" class="{{ $input }}">
                    </x-field>
                    <x-button type="submit">Make invite link</x-button>
                </form>
            @endif
        </x-card>
    @endunless

    @include('invitations.partials.pending', ['revokeRoute' => 'bid-admin.invitations.revoke', 'renewRoute' => 'bid-admin.invitations.renew', 'mayAct' => $mayAct, 'showEmployer' => true])

    <section aria-labelledby="access-heading" id="with-access" class="space-y-4">
        <h2 id="access-heading" class="text-2xl font-semibold text-primary">People with access</h2>
        <p class="text-muted">
            BID admins of the district, HR admins of its employers and its merchants' logins. Removing someone's access doesn't
            touch any money, sales or history. Inviting them again restores it.
        </p>
        @if ($members->isEmpty())
            <p class="text-muted">Nobody has access yet.</p>
        @else
            <x-rtable label="People with access">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">People with access</caption>
                    <thead><tr><th scope="col">Who</th><th scope="col">Role</th><th scope="col">Organization</th><th scope="col">Since</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($members as $row)
                            <tr data-member>
                                <td data-primary>{{ $row['label'] }}@if ($row['you']) <span class="text-muted">(you)</span>@endif</td>
                                <td data-label="Role">{{ $roleLabel($row['membership']->role) }}</td>
                                <td data-label="Organization">{{ $row['membership']->organizationName() }}</td>
                                <td data-label="Since">{{ $row['membership']->created_at?->timezone('America/New_York')->format('M j, Y') ?? '—' }}</td>
                                <td data-label="">
                                    @if ($row['removable'])
                                        <a href="{{ route('bid-admin.memberships.edit', $row['membership']) }}" class="tap-target font-semibold text-primary underline underline-offset-4">Remove access<span class="sr-only"> for {{ $row['label'] }}</span></a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>
</div>
</x-app-shell>
