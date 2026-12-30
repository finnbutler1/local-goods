{{-- Where I sign in, and a personal email for links (ADR 0061). Only for the person: HR never sees any of this. --}}
@php
    $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary';
    $kind = old('kind', $trusted ? 'personal' : 'move');
    $building = (bool) $user->employee?->employer?->isBuilding();
@endphp
<x-app-shell title="Sign-In Email" active="account">
<div class="max-w-2xl space-y-8">
    <header>
        <x-station-sign as="p">Your account</x-station-sign>
        <h1 class="page-title">Sign-in email</h1>
        <p class="page-lede">Your wallet is yours, even if you {{ $building ? 'move out' : 'leave your job' }}. An email address of your own keeps it that way.</p>
    </header>

    <x-card as="section" aria-labelledby="now-heading" class="space-y-3">
        <h2 id="now-heading" class="text-2xl font-semibold text-primary">How it is now</h2>
        <p>You sign in with <strong class="font-semibold text-ink"><x-breakable :value="$user->email" /></strong>.</p>
        @if ($isTheirOwn)
            <p>That address is your own, so links about your account go there.</p>
        @elseif ($personal !== null)
            <p>Links about your account, such as a password reset, go to <strong class="font-semibold text-ink"><x-breakable :value="$personal" /></strong>, and nowhere else.</p>
        @elseif ($trusted)
            <p>Links about your account go there too. {{ $building ? 'If anyone else can read that mailbox, add a personal email now, so they can\'t.' : 'If it\'s a work address and you leave your job, your old employer can read them. Add a personal email now, so they can\'t.' }}</p>
        @else
            <p>{{ $building ? 'We don\'t send password links there, because you moved out or your access was removed, and nobody confirmed that address.' : 'We no longer send password links there, because your employer told us you left or removed your access, and they may read that mailbox.' }} If you forget your password, we have nowhere to send a link. Move your sign-in to an address of your own.</p>
        @endif
        <p class="text-sm text-muted">Your {{ $building ? 'building' : 'employer' }} doesn't see whether you added a personal email or moved your sign-in.</p>
    </x-card>

    @if ($open !== null)
        <x-card as="section" aria-labelledby="open-heading" class="space-y-3" data-open-change>
            <h2 id="open-heading" class="text-2xl font-semibold text-primary">{{ $open->isByLocalGoods() ? 'Someone asked us to move your sign-in' : 'Waiting for you to open the link' }}</h2>
            <p>{{ $open->isByLocalGoods() ? 'Local Goods was asked to move it to another address. If that wasn\'t you, stop it here.' : 'If that address can be used, we emailed it a link. Open it in this browser. Nothing changes until you do.' }}</p>
            <form method="POST" action="{{ route('sign-in-email.stop') }}" data-busy="Stopping…">
                @csrf
                <x-button type="submit" variant="secondary">Stop this</x-button>
            </form>
        </x-card>
    @endif

    <x-card as="section" aria-labelledby="change-heading">
        <h2 id="change-heading" class="text-2xl font-semibold text-primary">Use an address of your own</h2>
        <form method="POST" action="{{ route('sign-in-email.store') }}" data-busy="Sending…" class="mt-4 space-y-5">
            @csrf
            <x-error-summary bag="signInEmail" :fields="['kind' => ['What to do', 'kind-personal'], 'new_email' => 'Your own email address', 'sign_in_password' => 'Your current password']" />
            <fieldset class="space-y-1">
                <legend class="font-semibold">What do you want to do?</legend>
                <label class="flex min-h-11 items-start gap-3 py-1">
                    <input type="radio" id="kind-personal" name="kind" value="personal" class="mt-1 size-5" @checked($kind === 'personal')>
                    <span><span class="font-semibold">Add it as my personal email</span><br><span class="text-sm text-muted">You sign in as now. Links about your account go to the new address only.</span></span>
                </label>
                <label class="flex min-h-11 items-start gap-3 py-1">
                    <input type="radio" name="kind" value="move" class="mt-1 size-5" @checked($kind === 'move')>
                    <span><span class="font-semibold">Move my sign-in to it</span><br><span class="text-sm text-muted">You sign in with the new address, and links go there too. The old address stops working here.</span></span>
                </label>
            </fieldset>
            <x-field name="new_email" label="Your own email address" :hint="$building ? 'One only you can read.' : 'Not a work address.'" :error="$errors->signInEmail->first('new_email') ?: null">
                <input id="new_email" name="new_email" type="email" required maxlength="254" autocomplete="email" value="{{ old('new_email', $personal ?? '') }}"
                       class="{{ $input }} {{ $errors->signInEmail->has('new_email') ? 'border-hold' : 'border-muted' }}">
            </x-field>
            <x-field name="sign_in_password" label="Your current password" :error="$errors->signInEmail->first('sign_in_password') ?: null">
                <x-password-input id="sign_in_password" autocomplete="current-password" required
                       class="{{ $input }} {{ $errors->signInEmail->has('sign_in_password') ? 'border-hold' : 'border-muted' }}" />
            </x-field>
            <p class="text-sm text-muted">We send a link to the new address, and a short notice with no link to the old one.</p>
            <x-button type="submit">Send the link</x-button>
        </form>
    </x-card>

    @if (! $trusted)
        <x-card as="section" aria-labelledby="trust-heading">
            <h2 id="trust-heading" class="text-2xl font-semibold text-primary">Is {{ $user->email }} still yours to use?</h2>
            <p class="mt-2">Only if nobody else can read that mailbox: we can send password links there again.</p>
            <form method="POST" action="{{ route('sign-in-email.trust') }}" data-busy="Saving…" class="mt-4 space-y-5">
                @csrf
                <x-error-summary bag="trustEmail" :fields="['mine' => 'Only I can read it', 'trust_password' => 'Your current password']" />
                <label class="flex min-h-11 items-start gap-3 py-1">
                    <input type="checkbox" id="mine" name="mine" value="1" required class="mt-1 size-5">
                    <span>Only I can read that mailbox.</span>
                </label>
                <x-field name="trust_password" label="Your current password" :error="$errors->trustEmail->first('trust_password') ?: null">
                    <x-password-input id="trust_password" autocomplete="current-password" required
                           class="{{ $input }} {{ $errors->trustEmail->has('trust_password') ? 'border-hold' : 'border-muted' }}" />
                </x-field>
                <x-button type="submit" variant="secondary">Send password links there again</x-button>
            </form>
        </x-card>
    @endif

    <p><a href="{{ route('account') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Back to your account</a></p>
</div>
</x-app-shell>
