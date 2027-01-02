{{-- About the person's own sign-in and wallet (ADR 0061): on Explore, the first page they see, and on the Wallet. --}}
@if (($move = \App\Services\Auth\SignInEmailChanges::openFor(auth()->user())) !== null && $move->isByLocalGoods())
    <x-card as="section" aria-labelledby="move-heading" class="space-y-3" data-move-warning>
        <h2 id="move-heading" class="text-2xl font-semibold text-hold">Someone asked us to move your sign-in</h2>
        <p>Local Goods was asked to move it to another address. If that wasn't you, stop it now.</p>
        <form method="POST" action="{{ route('sign-in-email.stop') }}" data-busy="Stopping…">
            @csrf
            <x-button type="submit">Stop this</x-button>
        </form>
    </x-card>
@endif
@if ($employee->hasLeft())
    @include('employee.partials.left')
{{-- A resident who confirmed their address already has one of their own (SignInEmail::movedOut). --}}
@elseif (\App\Http\Controllers\SignInEmailController::invites(auth()->user()) && ! ($building && auth()->user()->email_verified_at !== null))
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
