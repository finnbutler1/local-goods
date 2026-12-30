{{-- Sign-In Moves (ADR 0061): platform admin only. No address and no answer is ever shown here. --}}
@php
    $input = 'block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 focus-visible:border-primary';
    $day = fn ($at) => \App\Services\Auth\SignInEmailChanges::day($at);
    $who = fn ($change) => ($change->user->employee?->publicLabel() ?? 'Account #'.$change->user_id).' · '.($change->user->employee?->employer?->name ?? 'no employer');
@endphp
<x-app-shell title="Sign-In Moves" active="sign-in-moves">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">People &amp; access</x-station-sign>
        <h1 class="page-title">Sign-In Moves</h1>
        <p class="page-lede">For someone who left their job, can't log in, and wrote to us. Their old employer may read their work mailbox, so this takes four things: HR says they left, they name {{ $needed }} recent payments, the old address is told, and 14 days pass. If any is missing, nothing moves and the credits stay safe.</p>
    </header>

    <section aria-labelledby="open-heading" class="space-y-4">
        <h2 id="open-heading" class="stop-subtitle">Open now</h2>
        @forelse ($open as $change)
            <x-card class="space-y-3" data-move>
                <h3 class="text-xl font-bold">{{ $who($change) }}</h3>
                <ul class="list-disc space-y-1 pl-5">
                    <li>Asked on {{ $day($change->created_at) }}.</li>
                    <li>HR: {{ $change->hr_confirmed_at ? 'confirmed they left, '.$day($change->hr_confirmed_at) : 'not answered yet (the question is on their People page)' }}.</li>
                    <li>The person: {{ $change->proved_at ? 'named two payments, '.$day($change->proved_at) : 'hasn\'t named two payments yet. Wrong tries: '.$change->failed_proofs.' of '.\App\Services\Auth\SignInEmailChanges::TRIES }}.</li>
                    <li>The wait: {{ $change->waits_until ? 'until '.$day($change->waits_until) : 'starts when both are done and the old address is told' }}.</li>
                </ul>
                <div class="flex flex-wrap gap-3">
                    @if ($change->isReady())
                        @php $finish = \App\Support\Confirmations::finishSignInMove($change); @endphp
                        <form method="POST" action="{{ route('admin.sign-in-moves.complete', $change) }}" data-busy="Moving…" id="{{ $finish->formId() }}">
                            @csrf
                            <x-button type="submit" data-confirm="{{ $finish->dialogId() }}">Move the sign-in<span class="sr-only">: {{ $who($change) }}</span></x-button>
                        </form>
                    @elseif ($change->hr_confirmed_at && $change->proved_at && ! $change->waits_until)
                        <form method="POST" action="{{ route('admin.sign-in-moves.notify', $change) }}" data-busy="Sending…">
                            @csrf
                            <x-button type="submit" variant="secondary">Send the notice again<span class="sr-only">: {{ $who($change) }}</span></x-button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('admin.sign-in-moves.stop', $change) }}" data-busy="Stopping…">
                        @csrf
                        <x-button type="submit" variant="secondary">Stop<span class="sr-only">: {{ $who($change) }}</span></x-button>
                    </form>
                </div>
            </x-card>
            @if ($change->isReady())
                <x-confirm :confirmation="\App\Support\Confirmations::finishSignInMove($change)" />
            @endif
        @empty
            <p class="text-muted">None.</p>
        @endforelse
    </section>

    <section aria-labelledby="start-heading" class="max-w-xl space-y-4">
        <h2 id="start-heading" class="stop-subtitle">Start one</h2>
        @if ($emailOn)
            <p>First check that they can't log in: a password they remember still works, and they can move it themselves under Your account. Starting this moves nothing.</p>
            <form method="POST" action="{{ route('admin.sign-in-moves.store') }}" data-busy="Starting…" class="space-y-5">
                @csrf
                <x-error-summary :fields="['sign_in_email' => 'The address they sign in with now', 'new_email' => 'Their own address']" />
                <x-field name="sign_in_email" label="The address they sign in with now">
                    <input id="sign_in_email" name="sign_in_email" type="email" required maxlength="254" autocomplete="off" value="{{ old('sign_in_email') }}" class="{{ $input }}">
                </x-field>
                <x-field name="new_email" label="Their own address" hint="The one they wrote to us from.">
                    <input id="new_email" name="new_email" type="email" required maxlength="254" autocomplete="off" value="{{ old('new_email') }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit">Start</x-button>
            </form>
        @else
            <p>Email is off, so this can't be done.</p>
        @endif
    </section>

    @if ($ended->isNotEmpty())
        <section aria-labelledby="ended-heading" class="space-y-3">
            <h2 id="ended-heading" class="stop-subtitle">Ended</h2>
            <p class="text-sm text-muted">Deleted after {{ config('retention.sign_in_email_change_days') }} days. The audit log keeps who did what.</p>
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($ended as $change)
                    <li>{{ $who($change) }}: {{ $change->completed_at ? 'moved on '.$day($change->completed_at) : ($change->failed_proofs >= \App\Services\Auth\SignInEmailChanges::TRIES ? 'stopped after three wrong answers' : ($change->cancelled_at ? 'stopped on '.$day($change->cancelled_at) : 'ran out of time')) }}.</li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
</x-app-shell>
