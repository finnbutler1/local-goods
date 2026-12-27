@php
    use App\Models\User;
    use App\Support\Money;
    use App\Support\PaymentLimits;

    $input = 'block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2 focus-visible:border-primary';
    $pair = fn (?int $payment, ?int $daily) => $payment === null || $daily === null ? 'None' : Money::format($payment).' / '.Money::format($daily);
@endphp

<x-app-shell title="Payment Limits" active="payment-limits">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Payment Limits</x-station-sign>
        <h1 class="page-title">Payment Limits</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">The most that can clear without a person</p>
        <p class="page-lede">
            A payment over either limit waits for a person at the BID or Local Goods, however safe Redemption Fraud Detection says it is.
            The limits only make things stricter: they never clear a payment the AI held.
        </p>
        <ul class="mt-4 list-disc space-y-1 pl-5 text-muted">
            <li>Amounts include tax. A payment exactly at a limit can still clear.</li>
            <li>The 24-hour total is per employee, at every shop and for both ways of paying. Payments a person decided don't count.</li>
            <li>A change applies to new payments only. Redemption Fraud Detection is never told about the limits.</li>
            <li>With no valid limit, every payment waits for a person. Setting both to $0 does the same.</li>
        </ul>
    </header>

    <x-card as="section" aria-labelledby="current-heading">
        <h2 id="current-heading" class="text-xl font-semibold text-primary">Current limits</h2>
        @if ($current)
            <dl class="mt-3 grid gap-6 sm:grid-cols-2" data-current-limits>
                <div><dt class="text-muted">One payment</dt><dd class="mt-1 text-3xl font-semibold tabular text-ink">{{ Money::format($current->paymentCents) }}</dd></div>
                <div><dt class="text-muted">One employee in 24 hours</dt><dd class="mt-1 text-3xl font-semibold tabular text-ink">{{ Money::format($current->dailyCents) }}</dd></div>
            </dl>
        @else
            <p class="mt-2 font-semibold text-hold" data-current-limits><span aria-hidden="true">⚑</span> No valid limit is set, so every payment waits for a person.</p>
        @endif
    </x-card>

    @if ($review)
        @php($new = $review['new'])
        <x-card as="section" aria-labelledby="review-heading" data-limit-review>
            <h2 id="review-heading" class="text-xl font-semibold text-primary">Check the change</h2>
            <dl class="mt-3 grid gap-2 sm:grid-cols-[max-content_1fr] sm:gap-x-6">
                <dt class="text-muted">Now</dt><dd class="font-semibold">{{ $current?->label() ?? 'No valid limit: every payment waits' }}</dd>
                <dt class="text-muted">New</dt><dd class="font-semibold">{{ $new->label() }}</dd>
                <dt class="text-muted">Reason</dt><dd>{{ $review['reason'] }}</dd>
            </dl>
            <p class="mt-3 text-sm text-muted">Applies to new payments only. Payments already waiting still need a person.</p>
            <form method="POST" action="{{ route('admin.payment-limits.store') }}" data-busy="Saving the limits…" class="mt-4 space-y-4">
                @csrf
                <x-error-summary :fields="['limits_password' => ['Your password', 'limits-password']]" />
                <input type="hidden" name="payment_cents" value="{{ $new->paymentCents }}">
                <input type="hidden" name="daily_cents" value="{{ $new->dailyCents }}">
                <input type="hidden" name="reason" value="{{ $review['reason'] }}">
                <input type="hidden" name="reviewed_change_id" value="{{ $newestId }}">
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="confirm" value="1" required class="size-5 accent-primary">
                    Change the limits to {{ $new->label() }}
                </label>
                @if ($needsPassword)
                    <div class="sm:max-w-lg">
                        <x-field name="limits_password" id="limits-password" label="Your password" hint="Asked every time a limit is raised. Lowering one doesn't need it.">
                            <x-password-input id="limits-password" name="limits_password" autocomplete="current-password" required class="{{ $input }}" />
                        </x-field>
                    </div>
                @endif
                <div class="flex flex-wrap gap-3">
                    <x-button type="submit">Confirm the change</x-button>
                    <a href="{{ route('admin.payment-limits') }}" class="tap-target self-center font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary">Cancel</a>
                </div>
            </form>
        </x-card>
    @else
        <x-card as="section" aria-labelledby="change-heading">
            <h2 id="change-heading" class="text-xl font-semibold text-primary">Change the limits</h2>
            <form method="POST" action="{{ route('admin.payment-limits.review') }}" data-busy="Checking…" class="mt-4 grid gap-4 sm:max-w-lg">
                @csrf
                <x-error-summary :fields="['payment' => ['One payment', 'limit-payment'], 'daily' => ['One employee in 24 hours', 'limit-daily'], 'reason' => ['Reason', 'limit-reason']]" :others="true" />
                <x-field name="payment" id="limit-payment" label="One payment, in dollars" hint="0 to {{ intdiv(PaymentLimits::MAX_CENTS, 100) }}, like 50. 0 makes every payment wait.">
                    <input id="limit-payment" name="payment" type="text" inputmode="decimal" required value="{{ old('payment', $current ? Money::toDollars($current->paymentCents) : '') }}" class="{{ $input }}">
                </x-field>
                <x-field name="daily" id="limit-daily" label="One employee in 24 hours, in dollars" hint="0 to {{ intdiv(PaymentLimits::MAX_CENTS, 100) }}, and at least the limit for one payment.">
                    <input id="limit-daily" name="daily" type="text" inputmode="decimal" required value="{{ old('daily', $current ? Money::toDollars($current->dailyCents) : '') }}" class="{{ $input }}">
                </x-field>
                <x-field name="reason" id="limit-reason" label="Reason" hint="Kept in the log below with your initials.">
                    <input id="limit-reason" name="reason" type="text" required minlength="5" maxlength="500" value="{{ old('reason') }}" class="{{ $input }}">
                </x-field>
                <div><x-button type="submit">Review the change</x-button></div>
            </form>
        </x-card>
    @endif

    <section aria-labelledby="log-heading" class="space-y-3">
        <h2 id="log-heading" class="text-2xl font-semibold text-primary">Every change</h2>
        <p class="text-sm text-muted">One payment / one employee in 24 hours. Rows are never edited or deleted.</p>
        @if ($changes->isEmpty())
            <x-empty-state>No limit has been set, so every payment waits for a person.</x-empty-state>
        @else
            <x-rtable sticky label="Payment limit changes table">
                <table data-rtable="stack" class="w-full text-left">
                    <caption class="sr-only">Payment limit changes, newest first</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr>
                            <th scope="col" class="px-5 py-3 font-semibold sm:px-6">When (DC time)</th>
                            <th scope="col" class="px-5 py-3 font-semibold">Who</th>
                            <th scope="col" class="px-5 py-3 font-semibold">Change</th>
                            <th scope="col" class="px-5 py-3 font-semibold">Reason</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        @foreach ($changes as $row)
                            <tr data-limit-change>
                                <td data-primary class="px-5 py-3 tabular sm:px-6">{{ $row->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }}</td>
                                <td data-label="Who" class="px-5 py-3">{{ $row->changedBy ? User::initialsOf($row->changedBy->name) : ($row->previous_payment_cents === null ? 'Local Goods' : 'Removed account') }}</td>
                                <td data-label="Change" class="px-5 py-3 tabular">{{ $pair($row->previous_payment_cents, $row->previous_daily_cents) }} → {{ $pair($row->payment_cents, $row->daily_cents) }}</td>
                                <td data-label="Reason" class="px-5 py-3">{{ $row->reason }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>
</div>
</x-app-shell>
