<x-guest-shell title="Confirm your password">
    <h1 class="guest-title">Confirm your password</h1>
    <p class="mt-1 text-muted">This is a protected step. Enter your password to continue.</p>

    @if (session('notice'))
        <p role="status" class="mt-5 rounded-2xl border-2 border-edge bg-band p-4 font-semibold">{{ session('notice') }}</p>
    @endif

    <form method="POST" action="{{ route('password.confirm') }}" data-busy="Checking…" class="mt-6 space-y-5">
        @csrf
        <x-error-summary :fields="['password' => 'Password']" />
        <x-field name="password" label="Password">
            <x-password-input id="password" autocomplete="current-password" required autofocus
                   class="block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary {{ $errors->has('password') ? 'border-hold' : 'border-muted' }}" />
        </x-field>
        <x-button type="submit" size="lg" class="w-full">Confirm</x-button>
    </form>
</x-guest-shell>
