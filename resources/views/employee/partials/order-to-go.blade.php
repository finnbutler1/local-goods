{{-- Order to go on a shop's page (ADR 0023, ADR 0066): its menu and an amount. --}}
<x-card as="section" id="redeem" aria-labelledby="redeem-heading" class="scroll-mt-24">
    <x-station-sign heading-id="redeem-heading" class="-mx-5 -mt-5 mb-4 rounded-none rounded-t-[4px] sm:-mx-6 sm:-mt-6 sm:mb-5">Order to go</x-station-sign>
    <p class="mt-2 text-[0.9375rem]">Every redemption is checked by Redemption Fraud Detection before the merchant is paid. Larger payments, or several close together that add up, also wait for a person at the BID or Local Goods.</p>
    <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-muted">
        <x-money-mode />
        {{ \App\Support\StripeMode::active()
            ? 'Merchants are paid through Stripe (test mode) once a redemption clears. Your credits never touch a card.'
            : (\App\Support\StripeMode::blocked() ? 'Your credits work as usual. Payments to merchants are paused, so the shop is owed this and paid later.'
            : 'Merchant payouts are simulated on this server: no money moves.') }}
    </p>

    @if ($suspicious)
        <p class="mt-4 border-t-[3px] border-hold bg-hold-bg p-3 text-sm text-hold">
            Pre-filled with a suspicious pattern: the whole balance, as a round number. Confirm it to see Redemption Fraud Detection check it. A payment this large may wait for a person either way.
        </p>
    @endif

    @php $mine = old('merchant_id') !== null; @endphp
    {{-- Pick from the menu (display only: Redemption Fraud Detection sees just the total, ADR 0023). --}}
    <form method="POST" action="{{ route('employee.redeem') }}" data-busy="Checking your payment. This can take a few seconds." data-basket class="mt-5 space-y-5">
        @csrf
        <x-request-key action="order" />
        <x-error-summary :others="true" :fields="['items' => ['Menu', 'items'], 'amount' => ['Amount', 'amount']]" />
        <input type="hidden" name="merchant_id" value="{{ $shop->id }}">
        @if ($menu->isEmpty())
            <p data-no-menu>{{ $shop->name }} hasn't added a menu. Enter the amount you agreed with them.</p>
        @endif

        @include('employee.partials.basket-fields', ['prefix' => '', 'menu' => $menu, 'quantities' => $mine ? old('items', []) : [], 'amount' => $mine ? old('amount') : ($suspicious ? (string) intdiv($balance, 100) : null)])

        @can('redeem')
            <x-button type="submit" variant="accent" size="lg" class="w-full">Confirm redemption</x-button>
        @else
            <x-button type="submit" variant="accent" size="lg" class="w-full" disabled aria-describedby="read-only-note">Confirm redemption</x-button>
            <p id="read-only-note" class="text-sm text-muted">Read-only: judges can't make redemptions.</p>
        @endcan
    </form>
</x-card>
