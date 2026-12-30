{{-- Someone who left their job (ADR 0061): what stays theirs, and the work computer that may still be signed in. --}}
<x-card as="section" aria-labelledby="left-heading" data-left-notice class="space-y-4">
    @php $building = $employee->employer->isBuilding(); @endphp
    <h2 id="left-heading" class="text-2xl font-semibold text-primary">You {{ $building ? 'moved out of' : 'left' }} {{ $employee->employer->name }}</h2>
    <p>The credits here are still yours to spend. You won't get new ones from {{ $employee->employer->name }}.</p>
    @if (\App\Services\Auth\SignInEmailChanges::mayUse(auth()->user()) && \App\Services\Auth\SignInEmail::forLinks(auth()->user()) === null)
        <p>{{ $building ? 'We don\'t send password links to the address your building invited, because nobody confirmed it.' : 'Your old employer may read your work mailbox, so we no longer send password links there.' }} If you forget your password, you could lose this wallet.</p>
        <x-button :href="route('sign-in-email')">Move your sign-in to your own email</x-button>
    @endif
    @if (\App\Http\Controllers\OtherDevicesController::mayUse(auth()->user()) && ! \App\Services\Sandbox\Sandbox::active())
        <form method="POST" action="{{ route('account.other-devices') }}" data-busy="Logging out…" class="space-y-4">
            @csrf
            <input type="hidden" name="from" value="wallet">
            <p>Still logged in on a {{ $building ? 'shared' : 'work' }} computer? This ends every other login to your account. You stay logged in here.</p>
            <x-error-summary bag="otherDevices" :fields="['other_devices_password' => 'Your current password']" />
            <x-field name="other_devices_password" label="Your current password" :error="$errors->otherDevices->first('other_devices_password') ?: null">
                <x-password-input id="other_devices_password" autocomplete="current-password" required
                       class="block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary {{ $errors->otherDevices->has('other_devices_password') ? 'border-hold' : 'border-muted' }}" />
            </x-field>
            <x-button type="submit" variant="secondary">Log out of all other devices</x-button>
        </form>
    @endif
</x-card>
