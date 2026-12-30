{{-- Two recent payments, to prove who someone is (ADR 0061). Names no one, no employer and no address. --}}
@php $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary'; @endphp
<x-guest-shell title="Move your sign-in">
    <h1 class="guest-title">Move your sign-in</h1>
    @if ($proved)
        <p class="mt-4">Thank you. That matches. Next, your old employer confirms that you left. Then we tell your old address and wait 14 days, so nobody can move it without you noticing.</p>
        <p class="mt-3">We email this address when it's done. Your credits stay safe in the wallet meanwhile.</p>
    @else
        <p class="mt-2 text-muted">Tell us about {{ $count }} of your last ten payments with Local Goods credits, so we know it's you. Your old employer never sees this page or your answers.</p>
        <p class="mt-2 text-muted">Use payments that went through right away: one that waited for a person to decide doesn't count. A receipt you kept helps.</p>
        <p class="mt-2 font-semibold">{{ $triesLeft === 1 ? 'You have one try left.' : "You have {$triesLeft} tries." }} After that, nothing moves and the credits stay in the wallet.</p>
        <form method="POST" action="{{ route('sign-in-move.prove') }}" data-busy="Checking…" class="print-hide mt-6 space-y-8" autocomplete="off">
            @csrf
            <x-error-summary :others="true" :fields="collect(range(1, $count))->flatMap(fn ($n) => ['shop_'.$n => 'Payment '.$n.': shop', 'day_'.$n => 'Payment '.$n.': day', 'amount_'.$n => 'Payment '.$n.': amount'])->all()" />
            @foreach (range(1, $count) as $n)
                <fieldset class="space-y-4">
                    <legend class="text-xl font-bold">Payment {{ $n }}</legend>
                    <x-field :name="'shop_'.$n" label="Shop">
                        <select id="shop_{{ $n }}" name="shop_{{ $n }}" required class="{{ $input }} border-muted">
                            <option value="">Choose a shop</option>
                            @foreach ($shops as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </x-field>
                    <x-field :name="'day_'.$n" label="Day">
                        <input id="day_{{ $n }}" name="day_{{ $n }}" type="date" required class="{{ $input }} border-muted">
                    </x-field>
                    <x-field :name="'amount_'.$n" label="Exact amount" hint="In dollars, like 6.50.">
                        <input id="amount_{{ $n }}" name="amount_{{ $n }}" type="text" inputmode="decimal" required maxlength="8" class="{{ $input }} border-muted">
                    </x-field>
                </fieldset>
            @endforeach
            <x-button type="submit">Check my answers</x-button>
        </form>
    @endif
</x-guest-shell>
