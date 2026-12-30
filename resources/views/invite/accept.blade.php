{{-- Using an invite (ADR 0047 steps 6 and 7: employer, merchant or district). $state: new (make an account), sign-in (the
     email already has one), accept (signed in as the invited email), other (signed in
     as someone else) or sandbox (Try it yourself: a name only). With email off we can't
     check the email belongs to the person, so we never say it is verified. With email on
     (ADR 0047 step 10) the emailed link proves it; the copy link means a confirmation email. --}}
@php
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary';
    $org = $invitation->organization()?->name ?? 'an organization';
    $as = match ($invitation->role) {
        \App\Enums\Role::EmployerAdmin => $invitation->isForBuilding() ? 'a building manager' : 'an HR admin',
        \App\Enums\Role::BidAdmin => 'a BID admin',
        \App\Enums\Role::Merchant => 'the merchant login',
        default => $invitation->isForBuilding() ? 'a resident' : 'an employee',
    };
    $from = $invitation->invitedBy ? \App\Models\User::initialsOf($invitation->invitedBy->name) : null;
@endphp
<x-guest-shell title="Accept your invite" :tagline="($invitation->isForBuilding() ? \App\Enums\OrganizationKind::Building : \App\Enums\OrganizationKind::Employer)->tagline()">
    <h1 class="guest-title">Join {{ $org }} on Local Goods</h1>
    <p class="mt-3 text-muted" data-invite-summary>
        You've been invited as {{ $as }} of {{ $org }}{{ $from ? ', by '.$from : '' }}.
        This invite is for <strong class="font-semibold text-ink">{{ $invitation->email }}</strong> and works until
        {{ $invitation->expires_at->timezone('America/New_York')->format('F j, Y \a\t g:i A') }} Eastern.
    </p>

    @if (session('error'))
        <p role="alert" class="mt-5 rounded-2xl border-2 border-hold bg-hold-bg p-4 font-semibold text-hold" data-flash tabindex="-1">{{ session('error') }}</p>
    @endif

    @switch($state)
        @case('new')
            <form method="POST" action="{{ route('invite.accept') }}" data-busy="Setting up your account…" class="mt-8 space-y-5">
                @csrf
                <x-error-summary :fields="['name' => ['Your name', 'invite-name'], 'email' => ['Email', 'invite-email'], 'password' => ['Password', 'invite-password']]" />
                <x-field name="name" id="invite-name" label="Your name" :hint="$invitation->role === \App\Enums\Role::Employee ? ($invitation->isForBuilding() ? 'Your building manager sees your initials, not your name.' : 'Your employer\'s reports show your initials, not your name.') : 'Other people\'s pages show your initials, not your name.'">
                    <input id="invite-name" name="name" type="text" required maxlength="255" autocomplete="name" value="{{ old('name') }}" class="{{ $input }}">
                </x-field>
                @php
                    $emailHint = match (true) {
                        $emailProved => 'Type the email address this invite was sent to.',
                        $emailOn => 'Type the email address this invite was sent to. We\'ll email you a link to confirm it\'s yours.',
                        default => 'Type the email address this invite was sent to. We can\'t check that it\'s yours yet, so only use your own.',
                    };
                @endphp
                <x-field name="email" id="invite-email" label="Email" :hint="$emailHint">
                    <input id="invite-email" name="email" type="email" required maxlength="254" autocomplete="username" value="{{ old('email') }}" class="{{ $input }}">
                </x-field>
                <x-field name="password" id="invite-password" label="Password" hint="At least 8 characters.">
                    <x-password-input id="invite-password" name="password" autocomplete="new-password" required class="{{ $input }}" />
                </x-field>
                <x-field name="password_confirmation" id="invite-password-confirmation" label="Password again">
                    <x-password-input id="invite-password-confirmation" name="password_confirmation" autocomplete="new-password" required class="{{ $input }}" />
                </x-field>
                @include('partials.agree-terms')
                <x-button type="submit" size="lg" class="w-full">Create my account</x-button>
            </form>
            @break

        @case('sign-in')
            <p class="mt-6">{{ $hasOwner ? 'You already have a wallet here. Sign in with the email and password you use for it, and you\'ll come back here to accept.' : 'This email already has a Local Goods account. Sign in with it, and you\'ll come back here to accept.' }}</p>
            <x-button :href="route('login')" size="lg" class="mt-4 w-full">Sign in to accept</x-button>
            @break

        @case('accept')
            <form method="POST" action="{{ route('invite.accept') }}" data-busy="Accepting…" class="mt-8">
                @csrf
                <x-button type="submit" size="lg" class="w-full">Accept the invite</x-button>
            </form>
            @break

        @case('other')
            <p class="mt-6" data-invite-other-account>
                @if ($hasOwner)
                    You're signed in as <strong class="font-semibold text-ink">{{ $user->email }}</strong>, but this invite is for a wallet that belongs to another account. Log out, then sign in with the account you use for that wallet. The invite stays open.
                @else
                You're signed in as <strong class="font-semibold text-ink">{{ $user->email }}</strong>, but this invite is for
                <strong class="font-semibold text-ink">{{ $invitation->email }}</strong>. Log out, then sign in or set up the account the invite is for. The invite stays open.
                @endif
            </p>
            <form method="POST" action="{{ route('logout') }}" class="mt-4">
                @csrf
                <x-button type="submit" variant="secondary" size="lg" class="w-full">Log out</x-button>
            </form>
            @break

        @case('sandbox')
            <form method="POST" action="{{ route('invite.accept') }}" data-busy="Accepting…" class="mt-8 space-y-5">
                @csrf
                <p class="text-sm text-muted">In Try it yourself every login is made up and has no password: accepting signs this browser in as {{ $invitation->email }}.</p>
                <x-error-summary :fields="['name' => ['Name', 'invite-name']]" />
                <x-field name="name" id="invite-name" label="Name for this made-up login">
                    <input id="invite-name" name="name" type="text" required maxlength="255" value="{{ old('name') }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit" size="lg" class="w-full">Accept the invite</x-button>
            </form>
            @break
    @endswitch
</x-guest-shell>
