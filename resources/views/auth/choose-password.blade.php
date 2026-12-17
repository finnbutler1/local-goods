{{-- An emailed reset link lands here: /password/new#<token> (ADR 0047 step 10). The part
     after # never reaches the server; resources/js/app.js moves it into the hidden field and
     clears it from the address bar. Without JavaScript, paste the link: the server takes the
     token from it and never shows it back. --}}
@php
    $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary';
@endphp
<x-guest-shell title="Choose a new password">
    <h1 class="guest-title">Choose a new password</h1>
    <p class="mt-1 text-muted">Use the email address the link was sent to.</p>

    <form method="POST" action="{{ route('password.choose.store') }}" data-reset-link data-busy="Saving…" class="mt-6 space-y-5">
        @csrf
        <x-error-summary :fields="['reset_link' => ['Link from your email', 'reset-link'], 'email' => 'Email', 'password' => 'New password', 'password_confirmation' => 'Confirm new password']" />
        <input type="hidden" name="token" value="{{ $token }}" data-reset-token>

        <div data-reset-paste @if ($token !== '') hidden @endif>
            <x-field name="reset_link" id="reset-link" label="Link from your email" hint="If this box is showing, paste the whole link from the email here.">
                <input id="reset-link" name="reset_link" type="text" maxlength="600" autocomplete="off" value="" class="{{ $input }} font-mono {{ $errors->has('reset_link') ? 'border-hold' : 'border-muted' }}">
            </x-field>
        </div>

        <x-field name="email" label="Email">
            <input id="email" name="email" type="email" autocomplete="username" required maxlength="254"
                   value="{{ $email }}" class="{{ $input }} {{ $errors->has('email') ? 'border-hold' : 'border-muted' }}">
        </x-field>

        <x-field name="password" label="New password" hint="At least 8 characters.">
            <x-password-input id="password" autocomplete="new-password" required
                   class="{{ $input }} {{ $errors->has('password') ? 'border-hold' : 'border-muted' }}" />
        </x-field>

        <x-field name="password_confirmation" label="Confirm new password">
            <x-password-input id="password_confirmation" autocomplete="new-password" required class="{{ $input }} border-muted" />
        </x-field>

        <x-button type="submit" size="lg" class="w-full">Save new password</x-button>
    </form>

    <p class="mt-6 text-sm">
        <a href="{{ route('password.request') }}" class="tap-target font-semibold text-primary underline decoration-line decoration-2 underline-offset-4 hover:decoration-primary">Ask for a new link</a>
    </p>
</x-guest-shell>
