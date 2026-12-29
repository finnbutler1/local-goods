@php
    use App\Services\Districts\ShopStatus;
    use App\Services\Sandbox\Sandbox;
    use App\Support\Confirmations;
    use App\Support\Money;

    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $when = fn ($time) => $time->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A').' (DC time)';
    $hidden = 'Hidden from reviewers';
    // What can be done now: bag, route, confirmation, label, hint.
    $actions = array_filter([
        $manage && $shop->isTakingSales() ? ['suspend', 'suspend', Confirmations::suspendShop($shop), 'Suspend this shop', 'No new sales and no pay codes, at once. It is still paid what it has earned.'] : null,
        $manage && $shop->suspended_at && ! $shop->left_at ? ['reopen', 'reopen', Confirmations::reopenShop($shop), 'Open it again', 'Employees can spend credits there at once.'] : null,
        $platform && ! $shop->payouts_paused_at ? ['pause', 'pause-payouts', Confirmations::pausePayouts($shop), 'Pause payouts', 'Nothing is sent to its Stripe account. What it earns stays written down as owed.'] : null,
        $platform && $shop->payouts_paused_at ? ['resume', 'resume-payouts', Confirmations::resumePayouts($shop), 'Start payouts again', 'What it is owed is sent now.'] : null,
        $platform && ! $shop->left_at ? ['close', 'close', Confirmations::closeShop($shop), 'Close this shop for good', 'For a shop that has left, or has a new owner. The new owner applies as a new shop. What this one is owed is still paid.'] : null,
    ]);
@endphp
<x-app-shell :title="$shop->name.' · Shops'" active="shops">
<div class="admin-desk space-y-12">
    <header>
        <p class="mb-4"><a href="{{ route('bid-admin.shops') }}" class="tap-target {{ $link }}"><span aria-hidden="true">←</span> All shops</a></p>
        <x-station-sign as="p">Shop</x-station-sign>
        <h1 class="page-title">{{ $shop->name }}</h1>
        <p class="mt-4 flex flex-wrap gap-2" data-shop-status>
            <x-badge :tone="$shop->isTakingSales() ? 'ok' : ($shop->suspended_at ? 'hold' : 'neutral')" :wrap="true">{{ $shop->statusLabel() }}</x-badge>
            @if ($shop->payouts_paused_at) <x-badge tone="hold" :wrap="true">Payouts paused</x-badge> @endif
            @if ($shop->confirmation_needed_at) <x-badge tone="hold" :wrap="true">Waiting for Local Goods' check</x-badge> @endif
        </p>
    </header>

    <section aria-labelledby="facts-heading" class="rule-heavy">
        <h2 id="facts-heading" class="stop-subtitle">About this shop</h2>
        <dl class="mt-4 grid max-w-[60rem] gap-x-6 gap-y-3 border-t border-ink pt-3 sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted">Legal name</dt><dd data-legal-name>{{ $seesNames ? ($shop->legal_name ?? 'Not given: this shop joined before we asked') : $hidden }}</dd>
            <dt class="text-muted">License number</dt><dd class="tabular">{{ $seesNames ? ($shop->licence_number ?? 'Not given') : $hidden }}</dd>
            <dt class="text-muted">Address</dt><dd>{{ $shop->address ?? 'None' }}</dd>
            <dt class="text-muted">Owed to it now</dt><dd class="tabular" data-owed>{{ Money::format($owedCents) }}</dd>
            <dt class="text-muted">Waiting for a person</dt><dd class="tabular">{{ Money::format($heldCents) }}</dd>
        </dl>
    </section>

    @if ($change && $seesNames)
        @include('bid-admin.shops.change')
    @endif

    @if ($actions !== [])
        <section aria-labelledby="change-heading" class="decision-panel space-y-8 p-5 sm:p-6">
            <h2 id="change-heading" class="stop-subtitle">Change something</h2>
            @foreach ($actions as [$bag, $route, $confirm, $label, $hint])
                <div class="max-w-2xl border-t border-line pt-6">
                    <form method="POST" data-busy="Saving…" action="{{ route('bid-admin.shops.'.$route, $shop) }}" id="{{ $confirm->formId() }}" class="space-y-4">
                        @csrf
                        <x-error-summary :bag="$bag" :fields="['reason' => ['Why', $bag.'-reason']]" :others="true" />
                        <h3 class="text-lg font-bold">{{ $label }}</h3>
                        <p>{{ $hint }}</p>
                        <x-field name="reason" :id="$bag.'-reason'" label="Why" :hint="in_array($bag, ['suspend', 'pause', 'close'], true) ? 'The shop reads this on its dashboard. Employees never see it.' : 'Kept with the shop. Neither the shop nor employees see it.'" :error="$errors->{$bag}->first('reason') ?: null">
                            <textarea id="{{ $bag }}-reason" name="reason" rows="2" required minlength="5" maxlength="1000" class="block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary">{{ $errors->{$bag}->any() ? old('reason') : '' }}</textarea>
                        </x-field>
                        <x-button type="submit" variant="secondary" data-confirm="{{ $confirm->dialogId() }}">{{ $label }}</x-button>
                    </form>
                    <x-confirm :confirmation="$confirm" />
                </div>
            @endforeach
            @unless (Sandbox::active())<p class="text-sm text-muted">Each one asks for your password.</p>@endunless
        </section>
    @elseif ($seesNames && ! $manage)
        <p class="ledger-note max-w-[52rem] text-sm" data-shared-login>{{ ShopStatus::SHARED_LOGIN }}</p>
    @elseif (! $seesNames)
        <p class="ledger-note max-w-[52rem] text-sm"><span class="font-semibold">Read-only.</span> Only a BID admin or the platform admin changes a shop.</p>
    @endif

    <section aria-labelledby="history-heading" class="rule-heavy">
        <h2 id="history-heading" class="stop-subtitle">Every step</h2>
        @if ($history->isEmpty())
            <p class="mt-4 text-muted">Nothing has changed since it joined.</p>
        @else
            <ol class="mt-4 space-y-3">
                @foreach ($history as $change)
                    <li data-status-change><span class="font-semibold">{{ $change->label() }}</span>, {{ $when($change->created_at) }}, {{ $change->who() }}: {{ $seesNames ? $change->reason : $hidden }}</li>
                @endforeach
            </ol>
        @endif
        @if ($pastChanges->isNotEmpty() && $seesNames)
            <h3 class="mt-6 font-bold">Requests for a new name or address</h3>
            <ul class="mt-2 space-y-3">
                @foreach ($pastChanges as $past)
                    <li data-past-change><span class="font-semibold">{{ $past->kindLabel() }}: {{ lcfirst($past->statusLabel()) }}</span>, {{ $when($past->decided_at) }}@if ($past->decidedBy), {{ \App\Models\User::initialsOf($past->decidedBy->name) }}@endif{{ $past->reason ? ': '.$past->reason : '.' }}
                        @foreach ($past->differences() as $label => [$old, $new])<br><span class="text-sm text-muted">{{ $label }}: {{ $old ?? 'not given' }}, then {{ $new }}</span>@endforeach</li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
</x-app-shell>
