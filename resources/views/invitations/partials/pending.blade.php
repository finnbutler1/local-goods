{{-- Pending invites (ADR 0047 steps 6 and 7): $pending, $revokeRoute, $renewRoute, $mayAct,
     optional $showEmployer (an Organization column: employer, merchant or district). Judges see a masked email and no buttons. --}}
@php
    $readOnlyViewer = auth()->user()?->isReadOnly();
    $mask = function (string $email) {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'…@'.$domain;
    };
@endphp
<section aria-labelledby="pending-heading" id="pending-invites" class="space-y-4">
    <h2 id="pending-heading" class="text-2xl font-semibold text-primary">Pending invites</h2>
    @if ($pending->isEmpty())
        <p class="text-muted" data-no-pending-invites>No pending invites. Used, revoked and expired links don't show here.</p>
    @else
        <x-rtable label="Pending invites">
            <table data-rtable="stack" class="w-full text-left">
                <caption class="sr-only">Pending invites</caption>
                <thead>
                    <tr>
                        @if (! empty($showEmployer))<th scope="col">Organization</th>@endif
                        <th scope="col">Email</th>
                        <th scope="col">Role</th>
                        <th scope="col">For</th>
                        <th scope="col">Expires</th>
                        <th scope="col"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($pending as $invitation)
                        @php
                            $revoke = \App\Support\Confirmations::revokeInvitation($invitation);
                            $renew = \App\Support\Confirmations::newInvitationLink($invitation);
                        @endphp
                        <tr data-pending-invite>
                            @if (! empty($showEmployer))<td data-label="Organization">{{ $invitation->organizationName() }}</td>@endif
                            <td data-primary><x-breakable :value="$readOnlyViewer ? $mask($invitation->email) : $invitation->email" /></td>
                            <td data-label="Role">{{ match ($invitation->role) { \App\Enums\Role::EmployerAdmin => $invitation->isForBuilding() ? 'Building manager' : 'HR admin', \App\Enums\Role::BidAdmin => 'BID admin', \App\Enums\Role::Merchant => 'Merchant login', default => $invitation->isForBuilding() ? 'Resident' : 'Employee' } }}</td>
                            <td data-label="For">{{ $invitation->employee?->publicLabel() ?? '—' }}</td>
                            <td data-label="Expires">{{ $invitation->expires_at->timezone('America/New_York')->format('M j, g:i A') }}</td>
                            <td data-label="">
                                @if ($mayAct)
                                    <div class="flex flex-wrap gap-2">
                                        <form method="POST" action="{{ route($renewRoute, $invitation) }}" data-busy="Making a new link…" id="{{ $renew->formId() }}">
                                            @csrf
                                            <x-request-key :action="\App\Services\Forms\FormSubmissions::ROUTES[$renewRoute]" />
                                            <x-button type="submit" size="sm" variant="secondary" data-confirm="{{ $renew->dialogId() }}">New link</x-button>
                                        </form>
                                        <form method="POST" action="{{ route($revokeRoute, $invitation) }}" data-busy="Revoking…" id="{{ $revoke->formId() }}">
                                            @csrf
                                            <x-button type="submit" size="sm" variant="secondary" data-confirm="{{ $revoke->dialogId() }}">Revoke</x-button>
                                        </form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
        @if ($mayAct)
            @foreach ($pending as $invitation)
                <x-confirm :confirmation="\App\Support\Confirmations::revokeInvitation($invitation)" />
                <x-confirm :confirmation="\App\Support\Confirmations::newInvitationLink($invitation)" />
            @endforeach
        @endif
    @endif
</section>
