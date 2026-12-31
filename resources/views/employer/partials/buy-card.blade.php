{{-- "Buy credits", one step: the employer dashboard's and a residential building's (ADR 0062). The same form,
     routes and Stripe states for both; a building is never shown a fee per employee, because it never pays one.
     Needs App\Support\BuyCard::data(), $employer, $readOnly and $termsPending. --}}
@php
    use App\Services\Payments\StripeCheckout;
    use App\Support\EmployerPlatformFee;
    use App\Support\Money;
    use App\Support\PlatformFee;
    $building = $employer->isBuilding();
    $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-3 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary';
    // A sandbox with its own Stripe test account (ADR 0045 addendum): Stripe's card
    // form on this page when its publishable key is set, otherwise hosted Checkout.
    $sandboxStripe = \App\Services\Sandbox\SandboxStripe::available();
    $sandboxEmbedded = \App\Services\Sandbox\SandboxStripe::embeddedAvailable();
    // The sandbox's Buy credits button says Stripe only while a press would open Stripe
    // (on, and Checkouts left); otherwise the purchase is simulated, and the button says so.
    $sandboxCard = $sandboxStripe && \App\Services\Sandbox\SandboxCheckout::checkoutsLeft() > 0;
@endphp
            @php
                $buying = $buy['purchase'];
                // Only when a fee is on (ADR 0021, ADR 0042); with both off nothing here mentions fees, apart from the planned-fee preview.
                $feeLine = fn ($p) => match (true) {
                    $p->hasEmployerFee() => 'Credits '.Money::format($p->amount_cents).' + platform fee '.Money::format($p->employer_fee_cents)
                        .' ('.StripeCheckout::employerFeeLine($p).') = total '.Money::format($p->totalCents()),
                    $p->platform_fee_cents > 0 => 'Credits '.Money::format($p->amount_cents).' + platform fee '.Money::format($p->platform_fee_cents).' = total '.Money::format($p->totalCents()),
                    default => null,
                };
                $feeNotRefundable = 'The platform fee is Local Goods\' own revenue, not credits, and can\'t be refunded in this version.';
            @endphp
            <x-card as="section" id="buy" aria-labelledby="buy-heading" @class(['scroll-mt-24 min-w-0 self-start', 'xl:col-span-12' => $buy['state'] === 'paying', 'xl:col-span-5' => $buy['state'] !== 'paying'])>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="buy-heading" class="text-xl font-bold tracking-tight">Buy credits</h3>
                    <x-money-mode :mode="$sandboxStripe ? \App\Support\StripeMode::STRIPE : null" />
                </div>

                @if ($buy['state'] === 'paying')
                    {{-- Stripe's embedded Checkout (resources/js/checkout.js). Live: the credits unlock only when Stripe's webhook confirms.
                         Sandbox (ADR 0045 addendum): its own Stripe test account; recorded on return (sandbox-return), no webhook. --}}
                    <p class="mt-2">
                        Paying for <span class="whitespace-nowrap"><span id="buy-ref-{{ $buying->id }}" class="font-semibold">{{ $buying->reference }}</span> <x-copy-button :target="'buy-ref-'.$buying->id" what="purchase reference" /></span>:
                        <span class="tabular font-semibold">{{ Money::format($buying->amount_cents) }}</span> in credits.
                    </p>
                    @if ($line = $feeLine($buying))
                        <p class="tabular mt-1 font-semibold" data-fee-breakdown @if ($buying->hasEmployerFee()) data-employer-fee-live @endif>{{ $line }}@if ($buying->hasEmployerFee()) <span class="font-normal text-muted">({{ EmployerPlatformFee::moneyLabel($buying) }})</span>@endif</p>
                    @endif
                    @if ($buying->hasEmployerFee())
                        <p class="mt-1 text-sm" data-employer-fee-refunds>{{ $feeNotRefundable }}</p>
                    @endif
                    @if ($sandboxStripe)
                        <p id="test-card-hint" data-sandbox-stripe class="mt-3 rounded-xl border-2 border-accent bg-band p-3 text-sm font-semibold">
                            Stripe test mode (separate sandbox). {{ \App\Services\Sandbox\SandboxStripe::TEST_CARD_HINT }} Nothing reaches the live site.
                        </p>
                    @else
                        <p id="test-card-hint" class="mt-3 rounded-xl border-2 border-accent bg-band p-3 text-sm">
                            <strong>Test mode:</strong> use card <span class="tabular font-mono">4000 0000 0000 0077</span>, any future date, any CVC.
                            No real money moves. Stripe holds the money, not Local Goods.
                        </p>
                    @endif
                    @include('partials.customer-funds-note', ['stripe' => $stripe, 'who' => $building ? 'residents' : 'staff'])
                    <div class="print-hide mt-4 w-full min-w-0 overflow-hidden rounded-xl" data-embedded-checkout aria-label="Stripe payment form, test mode"
                         role="region" aria-describedby="test-card-hint"
                         data-stripe-key="{{ $checkoutKey }}"
                         data-secret-url="{{ route('employer.purchases.checkout', $buying) }}"
                         data-csrf="{{ csrf_token() }}" data-timeout-ms="15000">
                        {{-- With JS: a skeleton the height of Stripe's card form (resources/js/skeleton.js). Without JS: the noscript note below. --}}
                        <x-skeleton lines="6" class="[--skeleton-h:22rem]" />
                    </div>
                    {{-- Sandbox only: if Stripe's card form can't load or mount, Stripe's hosted page instead (resources/js/checkout.js). --}}
                    <noscript>
                        @if ($sandboxStripe)
                            <p class="mt-3 rounded-xl bg-band p-3 text-sm">The card form here needs JavaScript. You can pay on Stripe's own page instead.</p>
                            @include('dashboards.partials.sandbox-hosted-fallback', ['purchase' => $buying, 'auto' => false])
                        @else
                            <p class="mt-3 rounded-xl bg-band p-3 text-sm">Paying by card needs JavaScript, because the card form is Stripe's. Turn it on and reload this page.</p>
                        @endif
                    </noscript>
                    <div hidden tabindex="-1" role="alert" data-checkout-error class="mt-4 rounded-xl border-2 border-hold bg-hold-bg p-4 text-hold">
                        <p class="font-semibold" data-checkout-error-text>Payment didn't start. Nothing was charged.</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-button type="button" size="sm" variant="secondary" hidden data-checkout-reload>Reload the page</x-button>
                            <form method="POST" action="{{ route('employer.purchases.pay', $buying) }}" data-busy="Starting again…">
                                @csrf
                                <x-button type="submit" size="sm">Try again</x-button>
                            </form>
                            @if ($sandboxStripe)
                                @include('dashboards.partials.sandbox-hosted-fallback', ['purchase' => $buying, 'auto' => true])
                            @endif
                        </div>
                    </div>
                    @php $cancelBuying = \App\Support\Confirmations::cancelPurchase($buying); @endphp
                    <form method="POST" action="{{ route('employer.purchases.cancel', $buying) }}" data-busy="Cancelling…" class="mt-4" id="{{ $cancelBuying->formId() }}-buy">
                        @csrf
                        <x-button type="submit" variant="secondary" size="sm" data-confirm="{{ $cancelBuying->dialogId() }}-buy">Cancel payment</x-button>
                    </form>
                    <x-confirm :confirmation="$cancelBuying" :id="$cancelBuying->dialogId().'-buy'" :form="$cancelBuying->formId().'-buy'" />
                    <script src="https://js.stripe.com/endive/stripe.js"></script>
                @elseif ($buy['state'] === 'confirming')
                    {{-- Paid at Stripe; waiting for the signed webhook, which is the only thing that adds the credits. --}}
                    <div class="mt-4 rounded-xl border-2 border-accent bg-band p-4" role="status" tabindex="-1" data-flash
                         data-purchase-status-url="{{ route('employer.purchases.status', $buying) }}">
                        <p class="flex items-center gap-2 font-semibold" data-confirming-text>
                            <svg viewBox="0 0 24 24" fill="none" class="size-5 shrink-0 motion-safe:animate-spin" aria-hidden="true" data-confirming-spinner>
                                <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3"/>
                                <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
                            </svg>
                            Confirming with Stripe…
                        </p>
                        <p class="mt-1 text-sm" data-confirming-detail>
                            {{ Money::format($buying->amount_cents) }} in credits for {{ $buying->reference }}. They unlock as soon as Stripe confirms the payment to Local Goods, usually within a few seconds. This updates by itself.
                        </p>
                        <noscript><p class="mt-1 text-sm">Refresh this page to check.</p></noscript>
                        <p hidden class="mt-1 text-sm" data-confirming-timeout>
                            Still waiting for Stripe. {{ $buying->reference }} will show as paid in Purchases once Stripe confirms; refresh this page later to check.
                        </p>
                    </div>
                    @include('partials.customer-funds-note', ['stripe' => true, 'who' => $building ? 'residents' : 'staff'])
                @elseif ($paymentsBlocked)
                    {{-- Never simulated on the live site (ADR 0051): no form, so nothing can be bought. --}}
                    <div class="mt-3 rounded-xl border-2 border-hold bg-hold-bg p-3 text-hold" data-payments-blocked>
                        <p class="font-semibold">Payments aren't available right now.</p>
                        <p class="mt-1 text-sm">You can't buy credits until they're back. Nothing is charged. You can still give out the credits you have, and your {{ $building ? 'residents' : 'staff' }} can still spend theirs.</p>
                    </div>
                @else
                    @if ($buy['state'] === 'cancelled')
                        <div class="mt-3 rounded-xl border-2 border-accent bg-band p-3 text-sm" data-buy-cancelled>
                            <p><span class="font-semibold">Payment cancelled.</span> Nothing was charged for {{ $buying->reference }}. Press Try again to buy the same amount.</p>
                        </div>
                    @endif
                    <p class="mt-1 text-sm text-muted">
                        @if ($stripe)
                            Enter an amount and pay by card right here (Stripe test mode). The credits are ready to give once Stripe confirms the payment.
                        @elseif ($sandboxEmbedded)
                            Enter an amount and pay by card right here, on Stripe's card form. The credits are added once Stripe confirms the payment.
                        @elseif ($sandboxStripe)
                            Enter an amount and pay on Stripe's page. The credits are added when you come back and Stripe confirms the payment.
                        @elseif (\App\Services\Sandbox\Sandbox::active())
                            The credits are added straight away.
                        @else
                            Stripe isn't connected on this server, so buying is simulated: the credits are added straight away with no real money.
                        @endif
                    </p>
                    @if ($sandboxStripe)
                        {{-- ADR 0045 addendum: the sandbox's own Stripe test account, never the live one. --}}
                        <p data-sandbox-stripe class="mt-2 rounded-lg border-2 border-accent px-3 py-2 font-semibold">Stripe test mode (separate sandbox). {{ \App\Services\Sandbox\SandboxStripe::TEST_CARD_HINT }} Nothing reaches the live site.</p>
                    @elseif (\App\Services\Sandbox\Sandbox::active())
                        {{-- ADR 0045: a sandbox never contacts Stripe. --}}
                        <p data-sandbox-simulated class="mt-2 rounded-lg border-2 border-accent px-3 py-2 font-semibold">Simulated payment: no card is charged and Stripe is not contacted.</p>
                    @endif
                    @include('partials.customer-funds-note', ['stripe' => $stripe, 'who' => $building ? 'residents' : 'staff'])
                    @php
                        $feeHint = PlatformFee::enabled() ? ' A '.PlatformFee::label().' platform fee is added on top.' : '';
                        $prefill = old('purchase_amount', $buy['state'] === 'cancelled' ? Money::toDollars($buying->amount_cents) : $buyAmount);
                    @endphp
                    <form method="POST" action="{{ route('employer.purchases.store') }}" data-busy="{{ $stripe || $sandboxEmbedded ? 'Opening the payment form…' : ($sandboxStripe ? 'Opening Stripe…' : 'Buying…') }}" class="mt-4">
                        @csrf
                        <x-request-key action="buy-credits" />
                        <x-error-summary :fields="['purchase_amount' => 'Amount in dollars']" />
                        <fieldset @disabled($readOnly || $termsPending) class="space-y-4">
                            <legend class="sr-only">Buy credits</legend>
                            <x-field name="purchase_amount" label="Amount in dollars" :hint="($building ? 'For example 1000 covers a $100 move-in gift for 10 people.' : 'For example 6000 covers a $150 allowance for 40 people.').$feeHint">
                                <input id="purchase_amount" name="purchase_amount" type="text" inputmode="decimal" autocomplete="off" required placeholder="6000"
                                       value="{{ $prefill }}"
                                       class="{{ $input }} tabular @error('purchase_amount') border-hold @else border-muted @enderror">
                            </x-field>
                            @if (PlatformFee::enabled())
                                <p class="tabular text-sm font-semibold" aria-live="polite" data-fee-preview data-fee-basis-points="{{ PlatformFee::basisPoints() }}"></p>
                            @endif
                            @if ($employerFee['on'] && ! $building)
                                {{-- The employer platform fee (ADR 0042): added once a month, on the first purchase. --}}
                                <p class="text-sm" data-employer-fee-next="{{ $employerFee['adds'] ? 'adds' : 'none' }}" data-employer-fee-live>
                                    <span class="block font-semibold text-muted">{{ EmployerPlatformFee::formLabel() }}.</span>
                                    @if ($employerFee['adds'])
                                        <span class="tabular font-semibold">This purchase adds the platform fee for {{ EmployerPlatformFee::monthLabel($employerFee['month']) }}:
                                            {{ $employerFee['employees'] }} participating {{ Str::plural('employee', $employerFee['employees']) }} × {{ Money::format($employerFee['unit_cents']) }} = {{ Money::format($employerFee['cents']) }}.</span>
                                        Participating means they received credits last month. It's charged once a month, on the first purchase. {{ $feeNotRefundable }}
                                    @else
                                        No platform fee on this purchase: it's charged once a month, on the first purchase, for the employees who received credits last month.
                                    @endif
                                </p>
                            @endif
                            @unless ($building)
                                @include('employer.partials.tax-estimate', ['id' => 'buy-tax', 'mode' => 'buy', 'amounts' => [preg_match('/^\d{1,7}(\.\d{1,2})?$/', (string) $prefill) === 1 ? Money::toCents((string) $prefill) : 0]])
                            @endunless
                            <x-button type="submit" variant="accent" class="max-sm:w-full" :aria-describedby="$readOnly ? 'read-only-note' : ($termsPending ? 'terms-note' : null)">
                                {{ $buy['state'] === 'cancelled' ? 'Try again' : ($stripe ? 'Buy credits' : ($sandboxCard ? 'Buy credits (Stripe test mode, no real money)' : 'Buy credits (simulated, no real money)')) }}
                            </x-button>
                        </fieldset>
                    </form>
                    @unless ($employerFee['on'] || $building)
                        {{-- Display only (ADR 0042): the planned fee is built and tested but switched off during the pilot; nothing is charged. --}}
                        @php $mayOpenModel = auth()->user()?->hasRole(\App\Enums\Role::Judge, \App\Enums\Role::BidAdmin, \App\Enums\Role::PlatformAdmin); @endphp
                        <aside class="mt-6 rounded-xl border-2 border-line bg-band p-4 text-sm" aria-labelledby="planned-fee-heading" data-planned-fee-preview>
                            <p class="font-semibold text-muted">{{ config('projections.label') }}</p>
                            <h4 id="planned-fee-heading" class="mt-1 text-base font-bold">Planned platform fee (not charged during the pilot)</h4>
                            <p class="mt-1">
                                The plan is <span class="tabular font-semibold">{{ Money::format($employerFee['unit_cents']) }}</span> per participating employee per month,
                                added once a month to the first credit purchase. Participating means they received credits the month before.
                                @if ($employerFee['employees'] > 0)
                                    Last month {{ $employerFee['employees'] }} {{ Str::plural('employee', $employerFee['employees']) }} received credits here, so it would come to
                                    <span class="tabular font-semibold">{{ Money::format($employerFee['cents']) }}</span>.
                                @endif
                                Nothing is charged now.
                            </p>
                            <p class="mt-1">
                                The figure comes from the
                                @if ($mayOpenModel)
                                    <a href="{{ route('business-model') }}#assumptions" class="{{ $link }}">business model's stated assumptions</a>.
                                @else
                                    business model's stated assumptions.
                                @endif
                            </p>
                        </aside>
                    @endunless
                @endif
            </x-card>
