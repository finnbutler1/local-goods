{{-- The platform admin's invite links (ADR 0047 steps 6 and 7): employees and HR admins of any
     employer, BID admins of any district, and the login for any approved, live merchant.
     Removing access stays on Accounts → Remove access. --}}
@php
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $bidErrors = $errors->getBag('invite-bid');
    $shopErrors = $errors->getBag('invite-shop');
@endphp
<x-app-shell title="Invitations" active="invitations" context="Local Goods platform">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Platform admin</x-station-sign>
        <h1 class="page-title">Invitations</h1>
        <p class="page-lede">
            Invite an employee or HR admin to any employer, a BID admin to any district or the login for a merchant, and see
            every pending invite. Each link is shown once, works once,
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
        @include('invitations.partials.form', ['action' => route('admin.invitations.store'), 'keyAction' => 'admin-invite', 'employers' => collect([$employer]), 'refusal' => null])
    @endif

    <x-card as="section" aria-labelledby="invite-bid-heading" id="invite-bid">
        <h2 id="invite-bid-heading" class="text-2xl font-semibold text-primary">Invite a BID admin</h2>
        <p class="mt-2 text-muted">For a district's first BID admin, or another one. They see and act for that district only.</p>
        @if ($districts->isEmpty())
            <p class="mt-4 text-muted">There is no district yet.</p>
        @else
            <form method="POST" action="{{ route('admin.invitations.store') }}" data-busy="Making the link…" class="mt-5 space-y-5">
                @csrf
                <x-request-key action="admin-invite" />
                <input type="hidden" name="kind" value="bid_admin">
                <x-error-summary bag="invite-bid" :fields="['district_id' => ['District', 'invite-bid-district'], 'email' => ['Email', 'invite-bid-email']]" :others="true" />
                <x-field name="district_id" id="invite-bid-district" label="District" :error="$bidErrors->first('district_id') ?: null">
                    <select id="invite-bid-district" name="district_id" class="{{ $input }}">
                        @foreach ($districts as $d)
                            <option value="{{ $d->id }}" @selected(old('kind') === 'bid_admin' && (int) old('district_id') === $d->id)>{{ $d->name }}{{ $d->is_demo ? ' (demo)' : '' }}</option>
                        @endforeach
                    </select>
                </x-field>
                <x-field name="email" id="invite-bid-email" label="Their email" :error="$bidErrors->first('email') ?: null">
                    <input id="invite-bid-email" name="email" type="email" required maxlength="254" autocomplete="off" value="{{ old('kind') === 'bid_admin' ? old('email') : '' }}" class="{{ $input }}">
                </x-field>
                <x-password-again :confirmation="\App\Support\Confirmations::inviteBidAdmin()" />
                <x-button type="submit">Make BID admin invite link</x-button>
            </form>
        @endif
    </x-card>

    <x-card as="section" aria-labelledby="invite-shop-heading" id="invite-shop">
        <h2 id="invite-shop-heading" class="text-2xl font-semibold text-primary">Invite a merchant login</h2>
        <p class="mt-2 text-muted">For an approved, live merchant without a login. A shop has one login.</p>
        @if ($shops->isEmpty())
            <p class="mt-4 text-muted">Every live merchant already has a login.</p>
        @else
            <form method="POST" action="{{ route('admin.invitations.store') }}" data-busy="Making the link…" class="mt-5 space-y-5">
                @csrf
                <x-request-key action="admin-invite" />
                <input type="hidden" name="kind" value="merchant">
                <x-error-summary bag="invite-shop" :fields="['merchant_id' => ['Merchant', 'invite-shop-merchant'], 'email' => ['Email', 'invite-shop-email']]" :others="true" />
                <x-field name="merchant_id" id="invite-shop-merchant" label="Merchant" :error="$shopErrors->first('merchant_id') ?: null">
                    <select id="invite-shop-merchant" name="merchant_id" class="{{ $input }}">
                        @foreach ($shops as $m)
                            <option value="{{ $m->id }}" @selected(old('kind') === 'merchant' && (int) old('merchant_id') === $m->id)>{{ $m->name }}{{ $m->district ? ' · '.$m->district->name : '' }}</option>
                        @endforeach
                    </select>
                </x-field>
                <x-field name="email" id="invite-shop-email" label="Their email" :error="$shopErrors->first('email') ?: null">
                    <input id="invite-shop-email" name="email" type="email" required maxlength="254" autocomplete="off" value="{{ old('kind') === 'merchant' ? old('email') : '' }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit">Make merchant invite link</x-button>
            </form>
        @endif
    </x-card>

    @include('invitations.partials.pending', ['revokeRoute' => 'admin.invitations.revoke', 'renewRoute' => 'admin.invitations.renew', 'mayAct' => true, 'showEmployer' => true])
</div>
</x-app-shell>
