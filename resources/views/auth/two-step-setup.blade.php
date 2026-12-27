{{-- Staff must set up two-step sign-in before anything else opens (ADR 0056, RequireTwoStepSignIn). --}}
@php $settingUp = auth()->user()->two_factor_secret !== null; @endphp

<x-guest-shell title="Set up two-step sign-in" :back="false">
    <h1 class="guest-title">Set up two-step sign-in</h1>

    @foreach (['status' => 'border-ok bg-ok-bg text-ok', 'notice' => 'border-edge bg-band text-ink'] as $key => $tone)
        @if (is_string(session($key)) && ! str_contains(session($key), 'two-factor'))
            <p role="status" class="mt-5 rounded-2xl border-2 p-4 font-semibold {{ $tone }}">{{ session($key) }}</p>
        @endif
    @endforeach

    <p class="mt-3">Staff accounts can move money and change who has access, so a password alone isn't enough. From now on you also enter a six-digit code from an app on your phone.</p>

    @if ($settingUp)
        <section aria-labelledby="two-step-setup-heading" class="mt-8">
            @include('account.partials.two-step-setup')
        </section>
    @else
        <h2 class="mt-8 text-2xl font-semibold text-primary">Three steps, about two minutes</h2>
        <ol class="mt-3 list-decimal space-y-1.5 pl-5">
            <li>Install an authenticator app on your phone, if you don't have one.</li>
            <li>Scan a QR code with it, and enter the code it shows.</li>
            <li>Save your recovery codes. They let you in if you lose your phone.</li>
        </ol>
        <form method="POST" action="{{ route('two-factor.enable') }}" data-busy="Starting…" class="mt-6">
            @csrf
            <x-button type="submit" size="lg" class="w-full">Start setup</x-button>
        </form>
    @endif

    <p class="mt-8 text-sm text-muted">Until this is done, nothing else opens and nothing you send is saved. Stuck? <a href="{{ route('contact') }}" class="tap-target font-semibold text-primary underline underline-offset-4">Contact us</a>.</p>
    <form method="POST" action="{{ route('logout') }}" class="mt-4">
        @csrf
        <x-button type="submit" variant="ghost">Log out</x-button>
    </form>
</x-guest-shell>
