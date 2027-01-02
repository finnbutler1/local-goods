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
@endif
