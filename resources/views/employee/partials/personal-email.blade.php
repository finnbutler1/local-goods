{{-- Not urgent, so on Explore it comes after the shops (ADR 0066 addendum). --}}
{{-- A resident who confirmed their address already has one of their own (SignInEmail::movedOut). --}}
@if (! $employee->hasLeft() && \App\Http\Controllers\SignInEmailController::invites(auth()->user()) && ! ($building && auth()->user()->email_verified_at !== null))
    <x-card as="section" aria-labelledby="personal-heading" class="space-y-3" data-personal-email-invite>
        <h2 id="personal-heading" class="text-xl font-bold">Keep this wallet if you {{ $building ? 'move' : 'change jobs' }}</h2>
        <p>Add an email of your own, so nobody but you can reset your password. Your {{ $building ? 'building' : 'employer' }} doesn't see whether you did.</p>
        <div class="flex flex-wrap gap-3">
            <x-button :href="route('sign-in-email')" size="sm">Add a personal email</x-button>
            <form method="POST" action="{{ route('sign-in-email.later') }}" data-busy="Saving…">
                @csrf
                <x-button type="submit" size="sm" variant="secondary">Not now</x-button>
            </form>
        </div>
    </x-card>
@endif
