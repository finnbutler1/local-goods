{{-- Where the Money Is for a BID admin (ADR 0047 step 4, Finn's decision): their district only.
     Customer funds held for the district's employers, employees and merchants (DistrictFunds),
     never Local Goods' own money (Operating, money in hand, Stripe balances, sweeps) and never
     the platform-wide solvency check. Display only. --}}
@php
    use App\Support\Money;
@endphp

<x-app-shell title="Where the Money Is" active="money" :context="$district->contextLine()">
<div class="admin-desk space-y-14" data-district-funds>
    <header>
        <x-station-sign as="p">Customer funds in your district</x-station-sign>
        <h1 class="page-title">Where the Money Is</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">Where the money is in {{ $district->shortName() }}</p>
        <p class="page-lede">
            Employers pay for credits before anyone spends them. Until an employee spends them at a local merchant and the merchant is paid,
            that money is a promise Local Goods has made, held in a separate customer funds account.
        </p>
        <p class="mt-4 max-w-[52rem] border-t-[3px] border-ink bg-band px-4 py-3" data-district-view>
            <span class="font-semibold">This is {{ $district->name }}'s view:</span> only the credits and payments of employers, employees and
            merchants in your district. Local Goods' own accounts, Stripe balances, sweeps and the platform-wide solvency check are shown to
            Local Goods staff only.
        </p>
        <p class="mt-4 flex max-w-[52rem] flex-wrap items-center gap-2 text-sm text-muted">
            <x-money-mode />
            @if (\App\Support\HonestyLabels::demoForDistrict($district))
                <span>Demo data: all people and transactions are fictional. Seeded history is simulated, never actual money.</span>
            @else
                <span data-honesty-real>{{ \App\Support\HonestyLabels::realLine() }}</span>
            @endif
        </p>
    </header>

    <section aria-labelledby="district-funds-heading" class="rule-heavy" data-account="district-customer-funds">
        <h2 id="district-funds-heading" class="stop-subtitle text-2xl">Customer funds held for {{ $district->shortName() }}</h2>
        <div class="figure-cell">
            <p class="figure-label mt-6">Held for your district</p>
            <p class="money mt-1 text-5xl text-primary" data-district-total>{{ Money::format($funds['total_cents']) }}</p>
        </div>
        <x-rtable class="mt-6" label="Customer funds held for the district, by where they are">
            <table data-rtable="fit" class="statement text-left text-sm">
                <caption class="sr-only">Customer funds held for the district, by where they are</caption>
                <thead>
                    <tr><th scope="col" class="text-left">Where</th><th scope="col" class="text-right">Amount</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <th scope="row" data-primary class="font-normal">Credits bought by your district's employers, not yet given out</th>
                        <td data-label="Amount" class="tabular" data-district-employers>{{ Money::format($funds['employer_cents']) }}</td>
                    </tr>
                    <tr>
                        <th scope="row" data-primary class="font-normal">Credits held by their employees, not yet spent</th>
                        <td data-label="Amount" class="tabular" data-district-employees>{{ Money::format($funds['employee_cents']) }}</td>
                    </tr>
                    <tr>
                        <th scope="row" data-primary class="font-normal">Owed to your district's merchants, not yet transferred</th>
                        <td data-label="Amount" class="tabular" data-district-merchants>{{ Money::format($funds['merchant_cents']) }}</td>
                    </tr>
                    <tr>
                        <th scope="row" data-primary class="font-normal">
                            Held for review at your district's merchants: {{ $funds['held_count'] }} {{ Str::plural('payment', $funds['held_count']) }}
                        </th>
                        <td data-label="Amount" class="tabular" data-district-held>{{ Money::format($funds['held_cents']) }}</td>
                    </tr>
                </tbody>
            </table>
        </x-rtable>
    </section>

    <section aria-labelledby="district-count-heading" class="rule-heavy space-y-4 [&>p]:max-w-[52rem]">
        <h2 id="district-count-heading" class="stop-subtitle text-2xl">How we count this</h2>
        <p>Every figure is read from the credit ledger. An employer, employee or merchant counts here when it belongs to {{ $district->name }}:
            employers and merchants by their district, employees by their employer's.</p>
        <p>Each account counts only while it is above zero, as in Local Goods' own check. A payment is held from the moment
            Redemption Fraud Detection or the automatic payment limit holds it until a person approves or denies it; approved, it moves to what the merchant is owed.</p>
        <p>Unspent credits are customer funds held for the program, never Local Goods' money. Credits an employer hasn't given out can be
            refunded on request; credits given to an employee stay in their wallet. Credits have no expiry date today. The rule for real money isn't decided.</p>
    </section>
</div>
</x-app-shell>
