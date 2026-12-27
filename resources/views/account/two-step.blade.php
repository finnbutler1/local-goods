@php
    use App\Http\Middleware\GuardTwoStepSignIn;
    use Laravel\Fortify\Fortify;

    $user = auth()->user();
    $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 font-mono text-lg tracking-widest focus-visible:border-primary';
    $settingUp = $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null;
    $isOn = $user->hasEnabledTwoFactorAuthentication();
    // Recovery codes are shown once: only on the page right after they are made.
    $showCodes = $isOn && in_array(session('status'), [Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED, Fortify::RECOVERY_CODES_GENERATED], true);
    // Staff can't turn it off, only move it to a new phone (ADR 0056).
    $required = app(\App\Support\RequiredTwoStep::class)->appliesTo($user);
    $moveErrors = $errors->getBag(GuardTwoStepSignIn::MOVE_BAG);
    $codesErrors = $errors->getBag(GuardTwoStepSignIn::NEW_CODES_BAG);
    $password = 'block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 focus-visible:border-primary';
@endphp

<x-app-shell title="Two-Step Sign-In" active="account">
<div class="max-w-3xl space-y-8">
    <header>
        <x-station-sign as="p">Your account</x-station-sign>
        <h1 class="page-title">Two-Step Sign-In</h1>
        <p class="page-lede text-muted">{{ $required ? 'Required for staff.' : 'Optional.' }} After your password, sign-in also asks for a six-digit code from an authenticator app on your phone.</p>
    </header>

    @if ($isOn)
        <x-card as="section" aria-labelledby="two-step-status-heading">
            <h2 id="two-step-status-heading" class="text-2xl font-semibold text-primary">Two-step sign-in is on</h2>
            <p class="mt-2">Turned on {{ $user->two_factor_confirmed_at->copy()->timezone('America/New_York')->format('F j, Y') }}. Each time you log in with your password, you'll be asked for a code from your app.</p>
        </x-card>

        @if ($showCodes)
            <x-card as="section" aria-labelledby="recovery-codes-heading" class="print-hide rule-top">
                <h2 id="recovery-codes-heading" class="text-2xl font-semibold text-primary">Your recovery codes</h2>
                <p class="mt-2">If you lose your phone, each of these codes lets you log in once instead of a code from the app. <strong>Save them somewhere safe now: they won't be shown again.</strong></p>
                <ul aria-label="Recovery codes" class="mt-4 grid gap-2 font-mono text-lg sm:grid-cols-2">
                    @foreach ($user->recoveryCodes() as $code)
                        <li class="wrap-anywhere-safe rounded-lg bg-band px-3 py-2">{{ $code }}</li>
                    @endforeach
                </ul>
                <x-button :href="route('dashboard')" class="mt-5">I have saved these codes</x-button>
            </x-card>
        @endif

        <x-card as="section" aria-labelledby="two-step-codes-heading">
            <h2 id="two-step-codes-heading" class="text-2xl font-semibold text-primary">New recovery codes</h2>
            <p class="mt-2">New recovery codes replace the old ones, which stop working at once. This can't be undone.</p>
                <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}" data-busy="Checking…" class="mt-4 max-w-sm space-y-5">
                    @csrf
                    <x-error-summary :bag="GuardTwoStepSignIn::NEW_CODES_BAG" :fields="['codes_password' => 'Your password', 'codes_code' => 'Code or recovery code']" />
                    <x-field name="codes_password" label="Your password" :error="$codesErrors->first('codes_password') ?: null">
                        <x-password-input id="codes_password" autocomplete="current-password" required class="{{ $password }}" />
                    </x-field>
                    <x-field name="codes_code" label="Code or recovery code" hint="From the phone you use now, or a recovery code you haven't used." :error="$codesErrors->first('codes_code') ?: null">
                        <input id="codes_code" name="codes_code" type="text" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="64" required
                               class="{{ $input }} {{ $codesErrors->has('codes_code') ? 'border-hold' : 'border-muted' }}">
                    </x-field>
                    <x-button type="submit" variant="secondary">Get new recovery codes</x-button>
                </form>
        </x-card>

        @if ($required)
            <x-card as="section" aria-labelledby="two-step-move-heading">
                <h2 id="two-step-move-heading" class="text-2xl font-semibold text-primary">Move to a new phone</h2>
                <p class="mt-2">Your old phone and your recovery codes stop working, and you set up the new phone straight away. Until that is done, nothing else opens. Your other devices are logged out.</p>
                <form method="POST" action="{{ route('two-factor.disable') }}" data-busy="Checking…" class="mt-4 max-w-sm space-y-5">
                    @csrf
                    @method('DELETE')
                    <x-error-summary :bag="GuardTwoStepSignIn::MOVE_BAG" :fields="['move_password' => 'Your password', 'move_code' => 'Code or recovery code']" />
                    <x-field name="move_password" label="Your password" :error="$moveErrors->first('move_password') ?: null">
                        <x-password-input id="move_password" autocomplete="current-password" required class="{{ $password }}" />
                    </x-field>
                    <x-field name="move_code" label="Code or recovery code" hint="From the phone you use now, or a recovery code you haven't used." :error="$moveErrors->first('move_code') ?: null">
                        <input id="move_code" name="move_code" type="text" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="64" required
                               class="{{ $input }} {{ $moveErrors->has('move_code') ? 'border-hold' : 'border-muted' }}">
                    </x-field>
                    <x-button type="submit" variant="secondary">Move to a new phone</x-button>
                </form>
            </x-card>
        @else
            @php $turnOff = \App\Support\Confirmations::turnOffTwoStep(); @endphp
            <x-card as="section" aria-labelledby="two-step-off-heading">
                <h2 id="two-step-off-heading" class="text-2xl font-semibold text-primary">Turn it off</h2>
                <p class="mt-2">You will sign in with your password alone.</p>
                <form method="POST" action="{{ route('two-factor.disable') }}" data-busy="Turning off…" id="{{ $turnOff->formId() }}" class="mt-4">
                    @csrf
                    @method('DELETE')
                    <x-button type="submit" variant="secondary" data-confirm="{{ $turnOff->dialogId() }}">Turn off two-step sign-in</x-button>
                </form>
                <x-confirm :confirmation="$turnOff" />
            </x-card>
        @endif
    @elseif ($settingUp)
        <x-card as="section" aria-labelledby="two-step-setup-heading">
            @include('account.partials.two-step-setup')
        </x-card>
    @else
        <x-card as="section" aria-labelledby="two-step-start-heading">
            <h2 id="two-step-start-heading" class="text-2xl font-semibold text-primary">Two-step sign-in is off</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                <li>You need an authenticator app on your phone (any app that makes six-digit sign-in codes).</li>
                <li>Nothing changes until you scan the code and enter one from the app.</li>
                <li>You'll get recovery codes to use if you lose your phone.</li>
            </ul>
            <form method="POST" action="{{ route('two-factor.enable') }}" data-busy="Starting…" class="mt-5">
                @csrf
                <x-button type="submit">Set up two-step sign-in</x-button>
            </form>
        </x-card>
    @endif

    <p><a href="{{ route('account') }}" class="tap-target font-semibold text-primary underline decoration-line decoration-2 underline-offset-4 hover:decoration-primary">Back to your account</a></p>
</div>
</x-app-shell>
