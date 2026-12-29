{{-- One payment on Fraud Review, with the decision form while it waits. Needs $redemption, $showsWhy and $waiting (the paged list). --}}
@php
    use App\Support\Money;
    use App\Support\SignalPresenter;
@endphp
@php $why = $showsWhy || ! $redemption->neededAPerson(); @endphp
<li id="redemption-{{ $redemption->id }}" @class(['scroll-mt-24', 'border-b-[3px]! border-b-ink! pb-8!' => $redemption->isUnderReview(), 'py-4!' => $redemption->scored_by === 'seed'])>
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
        <div class="min-w-0">
            <p @class(['money', 'text-2xl' => $redemption->isUnderReview(), 'text-xl' => ! $redemption->isUnderReview()])>{{ Money::format($redemption->amount_cents) }} at {{ $redemption->merchant->name }}</p>
            @if ($for = $redemption->itemsSummary())
                <p class="break-words" data-items>{{ $for }} <span class="text-sm text-muted">(items are display only: not sent to Redemption Fraud Detection)</span></p>
            @endif
            <p class="text-sm text-muted">
                <span title="Employee initials and staff number: names are never shown outside an employee's own wallet">{{ $redemption->employee->publicLabel() }}</span>, {{ $redemption->employee->employer->name }} ·
                {{ $redemption->created_at->setTimezone('America/New_York')->format('M j, g:i A') }}
            </p>
            <p class="text-sm text-muted" data-channel>Channel: {{ $redemption->channelLabel() }} <span>(not sent to Redemption Fraud Detection)</span></p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($why && $redemption->risk_score !== null)
                <span class="money text-sm">Risk {{ $redemption->risk_score }}/100</span>
            @endif
            @if ($redemption->isGeneratedDemoActivity()) <x-demo-activity-badge /> @endif
            <x-status-badge :redemption="$redemption" />
        </div>
    </div>

    <p class="mt-2 text-sm" data-audit-trail>
        <span class="font-semibold">Path:</span> {{ implode(' → ', $why ? $redemption->auditTrail($showsWhy) : $redemption->plainTrail()) }}
    </p>

    @if ($redemption->scored_by === 'seed')
        <p class="mt-1 text-sm text-muted">Historical demo data, recorded before AI scoring was switched on.</p>
    @elseif (! $why)
        <p class="mt-2 text-sm text-muted" data-why-hidden>This payment waited for a person. Why it waited, and the reason for the decision, are shown only to the people who decide.</p>
    @else
        <div class="mt-5 grid gap-x-8 gap-y-6 md:grid-cols-12">
            <div class="md:col-span-7">
                <h3 class="entry-label">AI explanation</h3>
                <p class="mt-1.5 max-w-[60ch] text-lg leading-relaxed">{{ $redemption->ai_explanation }}</p>
                <dl class="mt-3 space-y-0.5 text-sm">
                    <div><dt class="inline font-semibold">AI decision:</dt> <dd class="inline">{{ $redemption->aiDecisionLabel() }}</dd>@if ($redemption->scored_by !== 'fallback')<span class="text-muted"> · scored by {{ $redemption->scored_by }}</span>@endif</div>
                    @if ($redemption->limit_reason !== null)
                        <div data-limit-reason="{{ $redemption->limit_reason }}"><dt class="inline font-semibold">{{ $redemption->isUnderReview() ? 'Waits for a person:' : 'Waited for a person:' }}</dt> <dd class="inline">{{ ucfirst($redemption->limitLabel($showsWhy)) }}</dd></div>
                    @endif
                    <div><dt class="inline font-semibold">Final decision:</dt> <dd class="inline">{{ $redemption->finalDecisionLabel() }}</dd></div>
                    @if ($redemption->decision)
                        <div><dt class="inline font-semibold">Reason:</dt> <dd class="inline">{{ $redemption->decision->reason }}</dd></div>
                    @endif
                </dl>
            </div>
            <div class="md:col-span-5">
                <h3 class="entry-label">Signals sent to the AI</h3>
                <dl class="mt-1.5 border-t border-ink text-sm">
                    @foreach (SignalPresenter::rows($redemption->signals ?? []) as $row)
                        <div class="flex gap-3 border-b border-line py-1.5">
                            <dt class="w-44 shrink-0 text-muted">{{ $row['label'] }}</dt>
                            <dd @class(['font-semibold text-hold' => $row['flagged']])>
                                @if ($row['flagged'])<span aria-hidden="true">⚑ </span><span class="sr-only">Flagged: </span>@endif{{ $row['value'] }}
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </div>
    @endif

    @if ($redemption->isUnderReview())
        <div class="decision-panel mt-6">
        <div class="decision-panel-head">
            <p class="text-sm">
                <span class="font-bold">@can('review', $redemption) Waiting for your decision. @else Waiting for a decision by the BID or Local Goods. @endcan</span>
                The {{ Money::format($redemption->amount_cents) }} is reserved from the employee's balance.
                <span data-review-time>{{ app(\App\Support\ReviewTimes::class)->line($redemption) }}</span>
            </p>
        </div>
        @can('review', $redemption)
            @php $bag = $errors->getBag("review{$redemption->id}"); @endphp
            @php $denyThis = \App\Support\Confirmations::denyHeldPayment($redemption); @endphp
            <form method="POST" action="{{ route('bid-admin.approve', $redemption) }}" data-busy="Saving your decision…" class="space-y-4 p-4 sm:p-5" id="{{ $denyThis->formId() }}">
                @csrf
                @if ($waiting->currentPage() > 1)<input type="hidden" name="waiting_page" value="{{ $waiting->currentPage() }}">@endif
                <x-error-summary :bag="'review'.$redemption->id" :fields="['reason' => ['Reason for your decision', 'reason-'.$redemption->id], 'denial' => ['Where the credit goes if denied', 'denial-'.$redemption->id]]" />
                <div class="space-y-1.5">
                    <label for="reason-{{ $redemption->id }}" class="block font-semibold">Reason for your decision <span class="font-normal text-muted">(required, kept with the decision)</span></label>
                    <textarea id="reason-{{ $redemption->id }}" name="reason" rows="2" required minlength="5" maxlength="500"
                              aria-describedby="reason-{{ $redemption->id }}-hint{{ $bag->has('reason') ? ' reason-'.$redemption->id.'-error' : '' }}"
                              @if ($bag->has('reason')) aria-invalid="true" @endif
                              class="block w-full max-w-3xl rounded-lg border-2 {{ $bag->has('reason') ? 'border-hold' : 'border-edge' }} bg-surface px-3 py-2 focus-visible:border-primary">{{ $bag->any() ? old('reason') : '' }}</textarea>
                    <p id="reason-{{ $redemption->id }}-hint" class="text-sm text-muted">For example: "Regular customer, receipt checked with the merchant." 5 to 500 characters.</p>
                    @if ($bag->has('reason'))
                        <p id="reason-{{ $redemption->id }}-error" class="text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span> {{ $bag->first('reason') }}</p>
                    @endif
                </div>
                <fieldset id="denial-{{ $redemption->id }}" class="space-y-1.5" @if ($bag->has('denial')) role="radiogroup" aria-invalid="true" aria-describedby="denial-{{ $redemption->id }}-error" @endif>
                    <legend class="font-semibold">If you deny it, where does the credit go?</legend>
                    @foreach (\App\Enums\DenialReason::cases() as $why)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="radio" name="denial" value="{{ $why->value }}" class="mt-0.5 size-5 shrink-0 accent-primary" @checked($bag->any() && old('denial') === $why->value)>
                            <span>{{ $why->label() }}</span>
                        </label>
                    @endforeach
                    @if ($bag->has('denial'))
                        <p id="denial-{{ $redemption->id }}-error" class="text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span> {{ $bag->first('denial') }}</p>
                    @endif
                </fieldset>
                {{-- Phones: two equal buttons with room between them. --}}
                <div class="grid grid-cols-2 gap-3 sm:flex sm:flex-wrap sm:gap-2">
                    <x-button type="submit" size="sm" aria-label="Approve {{ Money::format($redemption->amount_cents) }} at {{ $redemption->merchant->name }}">Approve</x-button>
                    <x-button type="submit" size="sm" variant="danger" class="bg-surface" formaction="{{ route('bid-admin.deny', $redemption) }}" aria-label="Deny {{ Money::format($redemption->amount_cents) }} at {{ $redemption->merchant->name }}" data-confirm="{{ $denyThis->dialogId() }}">Deny</x-button>
                </div>
                <p class="text-sm text-muted">Approve pays the merchant (one transfer, never two). Deny means no transfer, ever.</p>
            </form>
            <x-confirm :confirmation="$denyThis" :formaction="route('bid-admin.deny', $redemption)" />
        @endcan
        </div>
    @elseif ($redemption->reviewed_by)
        <p class="mt-4 text-sm text-muted">
            {{ match (true) {
                $redemption->isApproved() => 'The reserved credits were spent.',
                $redemption->isCancelled() => $redemption->cancelledLabel().' at the counter (paid another way, not a fraud denial): the credits went back to the employee.',
                ! $why => 'Not approved: no money went to the merchant.',
                default => 'Denied: the credits went back to the '.($redemption->decision?->credit_returned_to ?? 'employee').'.',
            } }}
        </p>
    @endif
</li>
