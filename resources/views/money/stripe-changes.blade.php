{{-- Stripe Changes (ADR 0051): what Stripe did that the app didn't ask for, and what a person still has to do.
     The platform admin presses; everyone else sees the same rows with the buttons greyed out, never an amount
     that shows how much Local Goods has earned. --}}
@php
    use App\Models\StripeChange;
    use App\Models\StripeShortfallSettlement;
    use App\Models\User;
    use App\Support\Confirmations;
    use App\Support\Money;
    use Illuminate\Support\Str;

    $input = 'block w-full rounded-xl border-2 bg-surface px-3 py-2.5 text-ink focus-visible:border-primary';
    $dc = fn ($at) => $at?->copy()->setTimezone('America/New_York')->format('M j, Y');
    $link = 'tap-target font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
@endphp

<x-app-shell title="Stripe Changes" active="stripe-changes" :context="$platform ? 'Local Goods platform' : $district?->contextLine()">
<div class="admin-desk space-y-14">
    <header>
        <x-station-sign as="p">Money that moved outside the app</x-station-sign>
        <h1 class="page-title">Stripe Changes</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">What Stripe changed, and what still needs a person</p>
        <p class="page-lede">
            Most money moves because someone pressed a button here. Sometimes it moves in Stripe itself: a refund, a cardholder's bank taking
            a payment back, or a payment to a shop being reversed. The ledger follows, and anything it can't settle by itself waits here.
        </p>
        <x-money-mode class="mt-3" />
        @unless ($may)
            <p id="view-only-note" class="ledger-note mt-4 text-sm" data-view-only>
                <span class="font-semibold">View only.</span> Only a Local Goods platform admin can press these buttons.
                @unless ($platform) What Local Goods pays from its own money isn't shown here. @endunless
            </p>
        @endunless
    </header>

    <section id="missing" aria-labelledby="missing-heading" class="scroll-mt-24 rule-heavy">
        <h2 id="missing-heading" class="stop-subtitle text-2xl">Money still missing</h2>
        <p class="mt-1.5 max-w-[52rem] text-muted">Stripe gave this money back to a cardholder, but the credits it bought had already been handed out. Until it is settled, that employer can't give out more credits, and a payment to a shop waits, still owed, if Stripe doesn't hold enough money for it.</p>
        @if ($missing->isEmpty())
            <x-empty-state class="mt-4">Nothing is missing.</x-empty-state>
        @else
            <ul class="mt-4 space-y-6">
                @foreach ($missing as $row)
                    @php
                        $change = $row['change'];
                        $purchase = $change->creditPurchase;
                        $id = 'change-'.$change->id;
                        $bag = $errors->getBag('change'.$change->id);
                        $collect = $row['options'][StripeShortfallSettlement::COLLECT] ?? null;
                        $cover = $row['options'][StripeShortfallSettlement::COVER] ?? null;
                        $collectRoute = route('admin.stripe-changes.collect', $change);
                        $coverRoute = route('admin.stripe-changes.cover', $change);
                        $formRoute = ($collect['most'] ?? 0) > 0 ? $collectRoute : $coverRoute;
                    @endphp
                    <li id="{{ $id }}" class="scroll-mt-24 rounded-2xl border-2 border-frame bg-surface p-5 sm:p-6" data-missing="{{ $row['open'] }}">
                        <h3 class="text-xl font-bold tracking-tight"><span class="tabular">{{ Money::format($row['open']) }}</span> missing · {{ $purchase?->employer->name ?? 'BID program fee' }}</h3>
                        <p class="mt-1 text-muted">
                            {{ $change->kind === StripeChange::KIND_DISPUTE ? 'The cardholder\'s bank took back' : 'A refund in Stripe returned' }}
                            {{ Money::format($row['took']) }}{{ $purchase ? ' of purchase '.$purchase->reference : '' }}{{ $change->stripe_created_at ? ' on '.$dc($change->stripe_created_at) : '' }}.
                            {{ $row['took'] > $row['open'] ? Money::format($row['took'] - $row['open']).' of it is settled.' : 'None of it is settled yet.' }}
                            <span class="block font-mono text-xs"><x-breakable :value="$change->stripe_id" /></span>
                        </p>
                        @if ($may && ($collect['most'] > 0 || $cover['most'] > 0))
                            <form method="POST" data-busy="Settling…" action="{{ $formRoute }}" id="{{ $id }}-form" class="decision-panel mt-5 space-y-4 p-4 sm:p-5">
                                @csrf
                                <x-error-summary :bag="'change'.$change->id" :fields="['reason' => ['Reason', $id.'-reason']]" others />
                                <input type="hidden" name="open_cents" value="{{ $row['open'] }}">
                                <input type="hidden" name="collect_cents" value="{{ $collect['most'] }}">
                                <input type="hidden" name="cover_cents" value="{{ $cover['most'] }}">
                                <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                                <x-field name="reason" :id="$id.'-reason'" label="Reason (required, kept with the decision)" hint="5 to 500 characters. BID admins and judges can read it: no names or card details." :error="$bag->first('reason') ?: null">
                                    <textarea id="{{ $id }}-reason" name="reason" rows="2" required minlength="5" maxlength="500" class="{{ $input }} {{ $bag->has('reason') ? 'border-hold' : 'border-edge' }}">{{ $bag->any() ? old('reason') : '' }}</textarea>
                                </x-field>
                                <ul class="space-y-1 text-sm text-muted">
                                    <li><strong class="text-ink">Collect</strong> takes it from the employer's unspent credits.{{ $collect['why'] ? ' Not possible now: '.$collect['why'] : '' }}</li>
                                    <li><strong class="text-ink">Cover</strong> pays it from fees Local Goods has earned.{{ $cover['why'] ? ' Not possible now: '.$cover['why'] : '' }}</li>
                                    <li>No money moves in Stripe either way.</li>
                                </ul>
                                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                                    @if ($collect['most'] > 0)
                                        <x-button type="submit" formaction="{{ $collectRoute }}" data-confirm="{{ Confirmations::settleShortfall($change, 'collect', $collect['most'])->dialogId() }}">Collect {{ Money::format($collect['most']) }}</x-button>
                                    @endif
                                    @if ($cover['most'] > 0)
                                        <x-button type="submit" variant="secondary" formaction="{{ $coverRoute }}" data-confirm="{{ Confirmations::settleShortfall($change, 'cover', $cover['most'])->dialogId() }}">Cover {{ Money::format($cover['most']) }}</x-button>
                                    @endif
                                </div>
                            </form>
                            @if ($collect['most'] > 0)
                                <x-confirm :confirmation="Confirmations::settleShortfall($change, 'collect', $collect['most'])" :form="$id.'-form'" :formaction="$collectRoute" />
                            @endif
                            @if ($cover['most'] > 0)
                                <x-confirm :confirmation="Confirmations::settleShortfall($change, 'cover', $cover['most'])" :form="$id.'-form'" :formaction="$coverRoute" />
                            @endif
                        @elseif ($may)
                            <p class="mt-4 text-hold">It can't be settled right now. {{ $collect['why'] }} {{ $cover['why'] }}</p>
                        @else
                            <div class="mt-4 flex flex-wrap gap-3">
                                <x-button disabled aria-describedby="view-only-note">Collect</x-button>
                                <x-button variant="secondary" disabled aria-describedby="view-only-note">Cover</x-button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section id="owed-again" aria-labelledby="owed-again-heading" class="scroll-mt-24 rule-heavy">
        <h2 id="owed-again-heading" class="stop-subtitle text-2xl">Owed to a merchant again</h2>
        <p class="mt-1.5 max-w-[52rem] text-muted">A payment to a shop was pulled back in Stripe. The shop earned that money, so it is owed again. It is never sent again by itself.</p>
        @if ($owed->isEmpty())
            <x-empty-state class="mt-4">No merchant is owed a reversed payment.</x-empty-state>
        @else
            <ul class="mt-4 space-y-6">
                @foreach ($owed as $row)
                    @php
                        $payout = $row['payout'];
                        $id = 'payout-'.$payout->id;
                        $bag = $errors->getBag('payout'.$payout->id);
                    @endphp
                    <li id="{{ $id }}" class="scroll-mt-24 rounded-2xl border-2 border-frame bg-surface p-5 sm:p-6" data-owed-again="{{ $row['owed'] }}">
                        <h3 class="text-xl font-bold tracking-tight">
                            @if ($row['owed'] > 0)<span class="tabular">{{ Money::format($row['owed']) }}</span> owed · @endif{{ $payout->merchant->name }}
                        </h3>
                        <p class="mt-1 text-muted">
                            {{ Money::format($payout->reversedCents()) }} of a {{ Money::format($payout->amount_cents) }} payment{{ $row['sale'] ? ' for sale #'.$row['sale']->id : '' }} was reversed in Stripe{{ $payout->reversed_at ? ' on '.$dc($payout->reversed_at) : '' }}.
                            @if ($payout->stripe_transfer_id)<span class="block font-mono text-xs"><x-breakable :value="$payout->stripe_transfer_id" /></span>@endif
                        </p>
                        @if ($sending = $row['sending'])
                            <p class="mt-3" data-being-paid-again>
                                <x-badge tone="hold">Being paid again</x-badge>
                                {{ Money::format($sending->payout->amount_cents) }}, decided by {{ User::initialsOf($sending->decidedBy->name) }}: “{{ $sending->reason }}”
                                @if ($sending->payout->failure_reason)<span class="block text-hold">{{ $sending->payout->failure_reason }}</span>@endif
                                @if ($may)<span class="block text-sm text-muted">Retry owed transfers on <a href="{{ route('admin.reconciliation') }}" class="{{ $link }}">Reconciliation</a> tries the same payment. It can never be sent twice.</span>@endif
                            </p>
                        @elseif ($may && $row['why'] === null)
                            @php $again = Confirmations::payAgain($payout, $row['owed']); @endphp
                            <form method="POST" data-busy="Paying again…" action="{{ route('admin.stripe-changes.pay-again', $payout) }}" id="{{ $again->formId() }}" class="decision-panel mt-5 space-y-4 p-4 sm:p-5">
                                @csrf
                                <x-error-summary :bag="'payout'.$payout->id" :fields="['reason' => ['Reason', $id.'-reason']]" others />
                                <input type="hidden" name="owed_cents" value="{{ $row['owed'] }}">
                                <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                                <x-field name="reason" :id="$id.'-reason'" label="Reason (required, kept with the decision)" hint="5 to 500 characters. BID admins and judges can read it: no names or card details." :error="$bag->first('reason') ?: null">
                                    <textarea id="{{ $id }}-reason" name="reason" rows="2" required minlength="5" maxlength="500" class="{{ $input }} {{ $bag->has('reason') ? 'border-hold' : 'border-edge' }}">{{ $bag->any() ? old('reason') : '' }}</textarea>
                                </x-field>
                                <p class="text-sm text-muted">Sends one new Stripe test-mode transfer for exactly this amount.</p>
                                <x-button type="submit" class="max-sm:w-full" data-confirm="{{ $again->dialogId() }}">Pay {{ Money::format($row['owed']) }} again</x-button>
                            </form>
                            <x-confirm :confirmation="$again" />
                        @elseif ($may)
                            <p class="mt-3 text-hold">It can't be paid again right now. {{ $row['why'] }} The money is still owed.</p>
                        @else
                            <div class="mt-4"><x-button disabled aria-describedby="view-only-note">Pay again</x-button></div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section id="not-recorded" aria-labelledby="not-recorded-heading" class="scroll-mt-24 rule-heavy">
        <h2 id="not-recorded-heading" class="stop-subtitle text-2xl">Not in our records yet</h2>
        <p class="mt-1.5 max-w-[52rem] text-muted">Stripe tells Local Goods about every change by itself, usually within seconds. If that message never came, the change is listed here.</p>
        @if ($report === null)
            <p class="mt-4" data-last-check>
                @if ($lastCheck === null)
                    {{ auth()->user()->isReadOnly() ? 'No daily check has finished yet.' : 'Local Goods staff compare the ledger with Stripe every day and see this list.' }}
                @else
                    The daily check on {{ $dc($lastCheck->finished_at) }} found {{ $lastCheck->mismatch_count === 0 ? 'no differences' : $lastCheck->mismatch_count.' '.Str::plural('difference', $lastCheck->mismatch_count) }} with Stripe{{ $lastCheck->fully_checked ? '.' : ', but not everything could be checked.' }}
                @endif
            </p>
        @else
            @unless ($report['complete'])
                <div role="alert" class="mt-4 rounded-2xl border-2 border-hold bg-hold-bg p-4 text-hold" data-not-fully-checked>
                    <p class="font-semibold"><span aria-hidden="true">⚑</span> Not fully checked, so this list may be missing something.</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5">
                        @foreach ($report['unread'] as $line)<li>{{ $line }}</li>@endforeach
                    </ul>
                </div>
            @endunless
            @if ($unrecorded->isEmpty() && $report['complete'])
                <x-empty-state class="mt-4">Every refund, dispute and reversal in Stripe is in the ledger. <a href="{{ route('admin.reconciliation') }}" class="{{ $link }}">See the full comparison</a></x-empty-state>
            @endif
            @if ($unrecorded->isNotEmpty())
            <ul class="mt-4 space-y-6">
                @foreach ($unrecorded as $group)
                    @php $record = Confirmations::recordFromStripe($group['parent'], $group['seen']); @endphp
                    <li class="rounded-2xl border-2 border-frame bg-surface p-5 sm:p-6" data-unrecorded="{{ $group['parent'] }}">
                        <h3 class="text-xl font-bold tracking-tight">{{ Str::ucfirst($group['what']) }}</h3>
                        <ul class="mt-2 list-disc space-y-1 pl-5">
                            @foreach ($group['items'] as $item)
                                <li>
                                    {{ Money::format(abs($item['cents'])) }}
                                    {{ match (true) {
                                        $item['kind'] === StripeChange::KIND_TRANSFER_REVERSAL => 'was reversed',
                                        $item['cents'] < 0 => 'came back after a '.$item['kind'],
                                        $item['kind'] === StripeChange::KIND_DISPUTE => 'was taken back by the cardholder\'s bank',
                                        default => 'was refunded',
                                    } }}
                                    <span class="font-mono text-xs text-muted"><x-breakable :value="$item['id']" /></span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="mt-3 max-w-[52rem] text-sm text-muted">
                            {{ str_starts_with($group['parent'], 'tr_')
                                ? 'Recording it makes that money owed again. Nothing is sent: paying it again is a separate decision.'
                                : 'Recording it takes the money off unspent credits, or gives back what returned. If the credits were already handed out, the rest shows up under Money still missing.' }}
                        </p>
                        @if ($may)
                            <form method="POST" data-busy="Reading Stripe…" action="{{ route('admin.stripe-changes.record') }}" id="{{ $record->formId() }}" class="mt-4">
                                @csrf
                                <input type="hidden" name="stripe_id" value="{{ $group['parent'] }}">
                                <input type="hidden" name="shown" value="{{ $group['seen'] }}">
                                <x-button type="submit" class="max-sm:w-full" data-confirm="{{ $record->dialogId() }}">{{ $record->confirmLabel }} from Stripe</x-button>
                            </form>
                            <x-confirm :confirmation="$record" />
                        @endif
                    </li>
                @endforeach
            </ul>
            @endif
        @endif
    </section>

    <section aria-labelledby="settled-heading" class="rule-heavy">
        <h2 id="settled-heading" class="stop-subtitle text-2xl">Settled</h2>
        @if ($done->isEmpty())
            <x-empty-state class="mt-4">Nothing has been settled yet.</x-empty-state>
        @else
            <x-rtable class="mt-4" label="Settled Stripe changes">
                <table data-rtable="stack" class="w-full text-left text-sm">
                    <caption class="sr-only">The newest decisions about Stripe changes: what was done, the amount, who decided and why</caption>
                    <thead><tr class="border-b border-line">
                        <th scope="col" class="px-5 py-3">What</th><th scope="col" class="px-5 py-3 text-right">Amount</th><th scope="col" class="px-5 py-3">About</th><th scope="col" class="px-5 py-3">Decided</th><th scope="col" class="px-5 py-3">Reason</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($done as $row)
                            <tr class="border-b border-line/60 align-top">
                                <th scope="row" data-primary class="px-5 py-3 font-semibold">{{ $row['what'] }}</th>
                                <td data-label="Amount" class="tabular px-5 py-3 text-right">{{ Money::format($row['cents']) }}</td>
                                <td data-label="About" class="px-5 py-3"><x-breakable :value="$row['about']" /></td>
                                <td data-label="Decided" class="px-5 py-3">{{ $dc($row['at']) }} by {{ $row['by'] ? User::initialsOf($row['by']->name) : 'Local Goods' }}</td>
                                <td data-label="Reason" class="wrap-anywhere-safe px-5 py-3">{{ $row['reason'] ? '“'.$row['reason'].'”' : 'It had already happened in Stripe' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
        @endif
    </section>
</div>
</x-app-shell>
