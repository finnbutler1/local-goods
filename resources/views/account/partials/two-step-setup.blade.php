{{-- The key and the code form of an unfinished two-step setup: on Your account, and on the setup page staff must finish (ADR 0056). --}}
@php
    use Laravel\Fortify\Fortify;

    // Null when it can't be read any more (made with another APP_KEY): start again with a new one.
    $setupKey = rescue(fn () => trim(chunk_split(Fortify::currentEncrypter()->decrypt(auth()->user()->two_factor_secret), 4, ' ')), null, false);
    $codeError = $errors->confirmTwoFactorAuthentication->first('code') ?: null;
    $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 font-mono text-lg tracking-widest focus-visible:border-primary';
@endphp

@if ($setupKey === null)
    <h2 id="two-step-setup-heading" class="text-2xl font-semibold text-primary">Start setup again</h2>
    <p class="mt-2">The setup key made earlier can no longer be read. Make a new one to carry on.</p>
    <form method="POST" action="{{ route('two-factor.enable') }}" data-busy="Starting…" class="mt-5">
        @csrf
        <input type="hidden" name="force" value="1">
        <x-button type="submit">Make a new setup key</x-button>
    </form>
@else
    <h2 id="two-step-setup-heading" class="text-2xl font-semibold text-primary">Finish setting up</h2>
    <p class="mt-2">Two-step sign-in is not on yet. It starts only after you enter a code from your app below.</p>

    <h3 class="mt-6 text-lg font-bold">1. Add Local Goods to your authenticator app</h3>
    <p class="mt-1">Scan this QR code with the app, or type the setup key instead.</p>
    <div class="mt-4 flex flex-wrap items-start gap-6">
        <div role="img" aria-label="QR code for your authenticator app. The setup key next to it holds the same information." class="print-hide w-fit rounded-lg bg-white p-4 [&_svg]:size-48">
            {!! str_replace('<svg ', '<svg aria-hidden="true" ', auth()->user()->twoFactorQrCodeSvg()) !!}
        </div>
        <div class="print-hide">
            <p class="font-bold">Setup key</p>
            <p class="wrap-anywhere-safe mt-1 font-mono text-lg">{{ $setupKey }}</p>
            <p class="mt-1 text-sm text-muted">Keep it to yourself: anyone with it can make your codes.</p>
        </div>
    </div>

    <h3 class="mt-6 text-lg font-bold">2. Enter the code the app shows</h3>
    <form method="POST" action="{{ route('two-factor.confirm') }}" data-busy="Checking…" class="mt-3 max-w-sm space-y-5">
        @csrf
        <x-error-summary bag="confirmTwoFactorAuthentication" :fields="['code' => 'Code from your app']" />
        <x-field name="code" label="Code from your app" hint="Six digits. It changes every 30 seconds." :error="$codeError">
            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus
                   class="{{ $input }} {{ $codeError ? 'border-hold' : 'border-muted' }}">
        </x-field>
        <x-button type="submit">Turn on two-step sign-in</x-button>
    </form>

    <form method="POST" action="{{ route('two-factor.disable') }}" data-busy="Cancelling…" class="mt-6">
        @csrf
        @method('DELETE')
        <x-button type="submit" variant="ghost">Cancel setup</x-button>
    </form>
@endif
