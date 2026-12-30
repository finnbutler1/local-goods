@php $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary'; @endphp

<x-app-shell title="Your Account" active="account">
<div class="space-y-8">
    <header class="max-w-3xl">
        <x-station-sign as="p">Your account</x-station-sign>
        <h1 class="page-title">{{ auth()->user()->name }}</h1>
        <p class="page-lede text-muted"><x-breakable :value="auth()->user()->email" /></p>
    </header>

    @if (auth()->user()->hasRole(\App\Enums\Role::Employee) && ($ownEmployee = auth()->user()->employee) !== null)
        <x-card as="section" aria-labelledby="receiving-credits-heading" class="max-w-xl">
            <h2 id="receiving-credits-heading" class="text-2xl font-semibold text-primary">Receiving credits</h2>
            <p class="mt-2">{{ $ownEmployee->hasOptedOutOfCredits() ? 'You have stopped receiving credits.' : 'You receive credits from your '.$ownEmployee->employer->organizationKind()->giver().'.' }}</p>
            <a href="{{ route('employee.credits') }}" class="tap-target mt-2 inline-flex font-semibold text-primary underline">Change whether you receive credits</a>
        </x-card>
    @endif

    {{-- Reviewers have no password: they sign in with their magic link. --}}
    {{-- Shared demo logins keep their password, so one judge can't lock out the rest. --}}
    @if (\App\Support\DemoLogins::isSharedLogin(auth()->user()))
    <p class="max-w-xl text-muted">This is a shared demo login, so its password can't be changed.</p>
    @elseif (! auth()->user()->isReadOnly())
    <x-card as="section" aria-labelledby="password-heading" class="max-w-xl">
        <h2 id="password-heading" class="text-2xl font-semibold text-primary">Change your password</h2>
        @if (\App\Support\DemoLogins::passwordSetByDeploy(auth()->user()))
            {{-- The platform admin's own login: demo:seed-accounts sets it from DEMO_PASSWORD_PLATFORM_ADMIN on every deploy. --}}
            <p class="mt-2 text-sm text-muted" data-platform-admin-password-note>{{ \App\Support\DemoLogins::PLATFORM_ADMIN_PASSWORD_ACCOUNT_NOTE }}</p>
        @endif
        <form method="POST" action="{{ route('user-password.update') }}" data-busy="Saving…" class="mt-4 space-y-5">
            @csrf
            @method('PUT')
            <x-error-summary bag="updatePassword" :fields="['current_password' => 'Current password', 'password' => 'New password', 'password_confirmation' => 'Confirm new password']" />
            <input type="hidden" name="email" value="{{ auth()->user()->email }}" autocomplete="username">

            <x-field name="current_password" label="Current password" :error="$errors->updatePassword->first('current_password') ?: null">
                <x-password-input id="current_password" autocomplete="current-password" required
                       class="{{ $input }} {{ $errors->updatePassword->has('current_password') ? 'border-hold' : 'border-muted' }}" />
            </x-field>
            <x-field name="password" label="New password" hint="At least 8 characters." :error="$errors->updatePassword->first('password') ?: null">
                <x-password-input id="password" autocomplete="new-password" required
                       class="{{ $input }} {{ $errors->updatePassword->has('password') ? 'border-hold' : 'border-muted' }}" />
            </x-field>
            <x-field name="password_confirmation" label="Confirm new password">
                <x-password-input id="password_confirmation" autocomplete="new-password" required
                       class="{{ $input }} border-muted" />
            </x-field>
            <x-button type="submit">Change password</x-button>
        </form>
    </x-card>
    @endif

    {{-- A personal email, and moving the sign-in (ADR 0061). --}}
    @if (\App\Services\Auth\SignInEmailChanges::mayUse(auth()->user()))
    <x-card as="section" aria-labelledby="sign-in-email-heading" class="max-w-xl">
        <h2 id="sign-in-email-heading" class="text-2xl font-semibold text-primary">Sign-in email</h2>
        <p class="mt-2">Add a personal email, or move your sign-in to it, so your wallet stays yours if you {{ auth()->user()->employee?->employer?->isBuilding() ? 'move out' : 'leave your job' }}.</p>
        <x-button :href="route('sign-in-email')" variant="secondary" class="mt-4">Manage your sign-in email</x-button>
    </x-card>
    @endif

    {{-- Two-step sign-in (required for staff, ADR 0056): real password accounts only (User::mayUseTwoStepSignIn). --}}
    @if (\App\Support\DemoLogins::isSharedLogin(auth()->user()))
    <p class="max-w-xl text-muted">This is a shared demo login, so two-step sign-in can't be turned on.</p>
    @elseif (auth()->user()->mayUseTwoStepSignIn())
    <x-card as="section" aria-labelledby="two-step-heading" class="max-w-xl">
        <h2 id="two-step-heading" class="text-2xl font-semibold text-primary">Two-step sign-in</h2>
        @if (auth()->user()->hasEnabledTwoFactorAuthentication())
            <p class="mt-2"><x-badge tone="ok">On</x-badge> Sign-in asks for a code from your authenticator app after your password.</p>
            <x-button :href="route('account.two-step')" variant="secondary" class="mt-4">Manage two-step sign-in</x-button>
        @else
            <p class="mt-2"><x-badge>Off</x-badge> Optional for you: also ask for a code from an authenticator app on your phone when you log in.</p>
            <x-button :href="route('account.two-step')" variant="secondary" class="mt-4">Set up two-step sign-in</x-button>
        @endif
    </x-card>
    @endif

    {{-- Log out of all other devices (ADR 0049): never on a login several people share. --}}
    @if (\App\Http\Controllers\OtherDevicesController::mayUse(auth()->user()))
    <x-card as="section" id="other-devices" aria-labelledby="other-devices-heading" class="max-w-xl scroll-mt-24">
        <h2 id="other-devices-heading" class="text-2xl font-semibold text-primary">Log out of all other devices</h2>
        <p class="mt-2 text-muted">Left yourself logged in somewhere else, or think someone has your login? This ends every other login to your account. You stay logged in here.</p>
        <form method="POST" action="{{ route('account.other-devices') }}" data-busy="Logging out…" class="mt-4 space-y-5">
            @csrf
            <x-error-summary bag="otherDevices" :fields="['other_devices_password' => 'Your current password']" />
            <x-field name="other_devices_password" label="Your current password" :error="$errors->otherDevices->first('other_devices_password') ?: null">
                <x-password-input id="other_devices_password" autocomplete="current-password" required
                       class="{{ $input }} {{ $errors->otherDevices->has('other_devices_password') ? 'border-hold' : 'border-muted' }}" />
            </x-field>
            <x-button type="submit" variant="secondary">Log out of all other devices</x-button>
        </form>
    </x-card>
    @endif

    {{-- Optional emails (ADR 0047 step 10): only while email is on, never for demo logins or judges. --}}
    @if (\App\Support\EmailDelivery::active() && ! auth()->user()->isReadOnly() && ! \App\Support\DemoLogins::isSharedLogin(auth()->user()))
    @php $optedOut = \App\Services\Email\EmailOptOuts::optedOutFor(auth()->user()->email); @endphp
    <x-card as="section" id="email-updates" aria-labelledby="email-updates-heading" class="max-w-xl scroll-mt-24">
        <h2 id="email-updates-heading" class="text-2xl font-semibold text-primary">Email updates</h2>
        <p class="mt-2 text-muted">Choose which optional emails we send to {{ auth()->user()->email }}. Invite links, links to confirm your email, password reset links and replies to messages you sent us always come.</p>
        <form method="POST" action="{{ route('account.email-preferences') }}" data-busy="Saving…" class="mt-4 space-y-3">
            @csrf
            <fieldset>
                <legend class="sr-only">Optional emails</legend>
                @foreach (\App\Enums\EmailCategory::cases() as $category)
                    <label class="flex min-h-11 items-start gap-3 py-1">
                        <input type="checkbox" name="categories[]" value="{{ $category->value }}" class="mt-1 size-5" @checked(! in_array($category, $optedOut, true)) data-email-category="{{ $category->value }}">
                        <span><span class="font-semibold">{{ $category->label() }}</span><br><span class="text-sm text-muted">{{ $category->description() }}</span></span>
                    </label>
                @endforeach
            </fieldset>
            <x-button type="submit" variant="secondary">Save email updates</x-button>
        </form>
    </x-card>
    @endif

    <section id="feedback" aria-labelledby="my-feedback-heading" class="scroll-mt-24">
        <h2 id="my-feedback-heading" class="text-2xl font-semibold text-primary">Your feedback</h2>
        @if (auth()->user()->isPublicReviewer())
            <p class="mt-2 text-muted">Use the Feedback button on any page. This account is shared, so past feedback isn't shown here.</p>
        @elseif ($feedback->isEmpty())
            <p class="mt-2 text-muted">Nothing yet. Use the Feedback button on any page.</p>
        @else
            <ul class="mt-3 space-y-3">
                @foreach ($feedback as $item)
                    <x-card as="li" id="feedback-{{ $item->id }}" class="scroll-mt-24">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-semibold">{{ $item->category->label() }} · {{ $item->rating }}/5 · {{ $item->severity->label() }}</p>
                            <x-badge :tone="$item->status === \App\Enums\FeedbackStatus::Fixed ? 'ok' : 'neutral'">{{ $item->status->label() }}</x-badge>
                        </div>
                        <p class="mt-1 text-sm text-muted"><x-breakable :value="$item->page_url" /></p>
                        <p class="mt-2 whitespace-pre-line">{{ $item->comment }}</p>
                        @if ($item->fixed_commit_sha)
                            <p class="mt-2 text-sm text-muted">Fixed in commit <code class="font-mono">{{ $item->fixed_commit_sha }}</code></p>
                        @endif
                        <details class="mt-3" @if ($errors->getBag('feedback-'.$item->id)->any()) open @endif>
                            <summary class="cursor-pointer text-sm font-semibold text-primary">Edit</summary>
                            <form method="POST" action="{{ route('feedback.update', $item) }}" data-busy="Saving…" class="mt-3 space-y-4">
                                @csrf
                                @method('PATCH')
                                <x-feedback-fields :prefix="'fb'.$item->id" :bag="'feedback-'.$item->id" :feedback="$item" :page-url="$item->page_url" />
                                <x-button type="submit" size="sm">Save changes</x-button>
                            </form>
                        </details>
                    </x-card>
                @endforeach
            </ul>
        @endif
    </section>
</div>
</x-app-shell>
