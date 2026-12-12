{{-- The platform admin's invite links for any employer (ADR 0047 step 6). Removing
     access stays on Accounts → Remove access. --}}
<x-app-shell title="Invitations" active="invitations" context="Local Goods platform">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Platform admin</x-station-sign>
        <h1 class="page-title">Invitations</h1>
        <p class="page-lede">
            Invite an employee or HR admin to any employer, and see every pending invite. Each link is shown once, works once,
            for one email, for {{ (int) config('invitations.days', 7) }} days. To remove someone's access, use
            <a href="{{ route('admin.accounts') }}" class="font-semibold text-primary underline underline-offset-4">Accounts</a>.
        </p>
    </header>

    @include('invitations.partials.new-link')

    @if ($employer === null)
        <p class="text-muted">There is no employer yet.</p>
    @else
        <form method="GET" action="{{ route('admin.invitations') }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <x-field name="employer" id="roster-employer" label="Show the roster of">
                <select id="roster-employer" name="employer" class="block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3">
                    @foreach ($employers as $e)
                        <option value="{{ $e->id }}" @selected($e->id === $employer->id)>{{ $e->name }}</option>
                    @endforeach
                </select>
            </x-field>
            <x-button type="submit" variant="secondary">Show</x-button>
        </form>
        @include('invitations.partials.form', ['action' => route('admin.invitations.store'), 'employers' => collect([$employer]), 'refusal' => null])
    @endif

    @include('invitations.partials.pending', ['revokeRoute' => 'admin.invitations.revoke', 'renewRoute' => 'admin.invitations.renew', 'mayAct' => true, 'showEmployer' => true])
</div>
</x-app-shell>
