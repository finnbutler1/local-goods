@php use App\Support\PasswordResets; @endphp

<x-guest-shell title="Log in">
    <h1 class="guest-title">Log in</h1>
    <p class="mt-3 text-muted">Accounts are created by the Local Goods team. There is no public sign-up.</p>
    <p class="rule-top mt-5 bg-band px-4 pb-3 text-sm">
        <span class="font-semibold">Reviewing Local Goods?</span>
        Open the personal link Finn sent you, or the public judge link in the README. No password needed.
    </p>

    @if (session('status'))
        <p role="status" class="mt-5 rounded-2xl border-2 border-ok bg-ok-bg p-4 font-semibold text-ok">{{ session('status') }}</p>
    @endif

    @if (session('notice'))
        <p role="status" class="mt-5 rounded-2xl border-2 border-edge bg-band p-4 font-semibold">{{ session('notice') }}</p>
    @endif

    <form method="POST" action="{{ route('login') }}" data-busy="Logging in…" class="mt-8 space-y-5">
        @csrf
        <x-error-summary :fields="['email' => 'Email', 'password' => 'Password']" />
        <x-field name="email" label="Email">
            <input id="email" name="email" type="email" autocomplete="username" required autofocus
                   value="{{ old('email') }}"
                   class="block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary @error('email') border-hold @else border-edge @enderror">
        </x-field>

        <x-field name="password" label="Password">
            <x-password-input id="password" autocomplete="current-password" required
                   class="block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary {{ $errors->has('password') ? 'border-hold' : 'border-edge' }}" />
        </x-field>

        <div>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="remember" value="1" @checked(old('remember')) aria-describedby="remember-hint" class="size-5 accent-primary">
                Keep me logged in on this device
            </label>
            <p id="remember-hint" class="mt-1 text-sm text-muted">For employees and shops. Staff accounts log in each time, and are logged out after {{ (int) config('staff_session.idle_minutes') }} minutes without activity or {{ (int) config('staff_session.max_hours') }} hours.</p>
        </div>

        @include('partials.agree-terms')

        <x-button type="submit" size="lg" class="w-full">Log in</x-button>
    </form>

    <p class="mt-6 text-sm text-muted">
        @if (PasswordResets::byEmail())
            <a href="{{ route('password.request') }}" class="font-semibold text-primary underline decoration-line decoration-2 underline-offset-4 hover:decoration-primary">Forgot password?</a>
            <span class="mt-2 block" data-platform-admin-password-note>{{ \App\Support\DemoLogins::PLATFORM_ADMIN_PASSWORD_NOTE }}</span>
        @else
            Forgot your password? Contact the admin to reset your password.
        @endif
    </p>
</x-guest-shell>
