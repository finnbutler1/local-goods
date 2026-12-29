{{-- A shop's request for a new name or address (ADR 0058). $change, $manage, $link. --}}
@php
    use App\Services\Districts\Checks\DcLicences;
    use App\Services\Districts\ShopChanges;
    $checks = $change->checks();
    $blocked = ShopChanges::blocked($change);
    $mark = fn ($line) => $line->passed() ? '✓' : ($line->result === 'failed' ? '✕' : '–');
@endphp
<section aria-labelledby="request-heading" class="decision-panel space-y-6 p-5 sm:p-6" data-change-request>
    <h2 id="request-heading" class="stop-subtitle">{{ $change->kindLabel() }}: waiting for you</h2>
    <p>The shop asked on {{ $change->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y') }}. Its old details stay in use until you approve. After that, a person at Local Goods checks the shop again and its payouts wait.</p>
    <dl class="grid max-w-[60rem] gap-x-6 gap-y-3 sm:grid-cols-[max-content_1fr]">
        @foreach ($change->differences() as $label => [$old, $new])
            <dt class="text-muted">{{ $label }}</dt><dd>{{ $old ?? 'Not given' }} <span aria-hidden="true">→</span><span class="sr-only">changes to</span> <span class="font-semibold">{{ $new }}</span></dd>
        @endforeach
        @foreach ($checks as $name => $line)
            <dt class="text-muted">{{ $line->label() }}</dt><dd data-check="{{ $name }}"><span class="font-semibold {{ $line->passed() ? 'text-ok' : 'text-hold' }}"><span aria-hidden="true">{{ $mark($line) }}</span> {{ $line->resultLabel() }}.</span> {{ $line->sentence() }}</dd>
        @endforeach
    </dl>
    <p class="text-sm text-muted">These checks only report, and no AI is asked. <a href="{{ DcLicences::recordUrl($change->new_details['licence_number']) }}" target="_blank" rel="noopener noreferrer" class="tap-target {{ $link }}">See DC's record for this license (opens in a new tab)</a></p>
    @if ($manage)
        <form method="POST" data-busy="Checking again…" action="{{ route('bid-admin.shop-changes.recheck', $change) }}">
            @csrf
            <x-button type="submit" variant="secondary" size="sm">Run these checks again</x-button>
        </form>
        <form method="POST" data-busy="Saving…" action="{{ route('bid-admin.shop-changes.approve', $change) }}" class="max-w-2xl space-y-4 border-t border-line pt-6">
            @csrf
            <x-error-summary bag="change" :fields="['reason' => ['Why', 'change-reason']] + collect($checks)->mapWithKeys(fn ($l, $n) => ['explanations.'.$n => [$l->label(), 'change-explain-'.$n]])->all()" :others="true" />
            <input type="hidden" name="seen" value="{{ ShopChanges::key($change) }}">
            @foreach ($checks as $name => $line)
                @if ($line->needsExplanation() && $blocked === null)
                    <x-field :name="'explanations['.$name.']'" :id="'change-explain-'.$name" :label="$line->label().': why you approve anyway'" hint="Only needed to approve." :error="$errors->change->first('explanations.'.$name) ?: null">
                        <input id="change-explain-{{ $name }}" name="explanations[{{ $name }}]" type="text" maxlength="500" value="{{ old('explanations.'.$name) }}" class="block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary">
                    </x-field>
                @endif
            @endforeach
            <x-field name="reason" id="change-reason" label="Why" hint="If you don't approve, the shop reads this." :error="$errors->change->first('reason') ?: null">
                <textarea id="change-reason" name="reason" rows="2" required minlength="5" maxlength="1000" class="block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary">{{ $errors->change->any() ? old('reason') : '' }}</textarea>
            </x-field>
            @if ($blocked)<p class="font-semibold text-hold" data-cannot-approve><span aria-hidden="true">⚑</span> {{ $blocked }}</p>@endif
            <div class="flex flex-wrap gap-3">
                <x-button type="submit" :disabled="$blocked !== null">Approve the change</x-button>
                <x-button type="submit" variant="secondary" formaction="{{ route('bid-admin.shop-changes.decline', $change) }}">Don't approve</x-button>
            </div>
        </form>
    @endif
</section>
