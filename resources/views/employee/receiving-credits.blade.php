{{-- Receiving credits (ADR 0046): the employee's own choice. No reason is asked for. --}}
@php
    $readOnly = auth()->user()->isReadOnly();
    // The shared demo employee login, on the live site: shown, but can't be changed (works in a sandbox).
    $sharedLocked = ! $readOnly && ! \App\Support\DemoLogins::mayChangeCreditSetting(auth()->user());
    $locked = $readOnly || $sharedLocked;
    $lockedNote = $readOnly ? 'read-only-note' : ($sharedLocked ? 'shared-login-note' : null);
    $optedOut = $employee->hasOptedOutOfCredits();
    $giver = $employee->employer->organizationKind()->giver();
    $stop = \App\Support\Confirmations::stopReceivingCredits($giver);
@endphp

<x-app-shell title="Receiving Credits" active="employee.credits">
<div class="max-w-2xl space-y-6">
    <header>
        <x-station-sign as="p">Your account</x-station-sign>
        <h1 class="page-title">Receiving Credits</h1>
        <p class="page-lede text-muted">You choose whether your {{ $giver }} can give you credits. You don't need to give a reason.</p>
    </header>

    <x-card as="section" aria-labelledby="receiving-heading" data-receiving-credits="{{ $optedOut ? 'off' : 'on' }}">
        <h2 id="receiving-heading" class="text-2xl font-semibold text-primary">
            {{ $optedOut ? 'You have stopped receiving credits' : 'You receive credits' }}
        </h2>

        @if ($optedOut)
            <p class="mt-3">Since {{ $employee->credits_opted_out_at->setTimezone(config('fraud.timezone'))->format('F j, Y') }}, your {{ $giver }} can't give you credits.</p>
        @else
            <p class="mt-3">Your {{ $giver }} can give you credits, for example {{ $giver === 'building' ? 'a move-in gift or a monthly amount' : 'your monthly allowance or a birthday credit' }}.</p>
        @endif
        <p class="mt-2">Credits already in your wallet stay yours either way, and you can still spend them. Credits have no expiry date today. The rule for real money isn't decided.</p>

        @if ($readOnly)
            <p id="read-only-note" class="mt-4 text-sm text-muted">Read-only: judges can't change anyone's setting.</p>
        @elseif ($sharedLocked)
            <p id="shared-login-note" class="mt-4 text-sm text-muted" data-shared-login-note>Not available on the shared demo account — try it in @if (\App\Services\Sandbox\Sandbox::enabled())<a href="{{ route('sandbox.show') }}" class="font-semibold text-primary underline">Try it yourself</a>@else Try it yourself @endif.</p>
        @endif

        <form method="POST" action="{{ route('employee.credits.update') }}" class="mt-5"
              data-busy="{{ $optedOut ? 'Starting…' : 'Stopping…' }}"
              @unless ($optedOut) id="{{ $stop->formId() }}" @endunless>
            @csrf
            <input type="hidden" name="receive" value="{{ $optedOut ? '1' : '0' }}">
            @if ($optedOut)
                <x-button type="submit" class="max-sm:w-full" :disabled="$locked" :aria-describedby="$lockedNote">Start receiving credits again</x-button>
            @else
                <x-button type="submit" variant="secondary" class="max-sm:w-full" data-confirm="{{ $stop->dialogId() }}" :disabled="$locked" :aria-describedby="$lockedNote">Stop receiving credits</x-button>
            @endif
        </form>
    </x-card>

    @unless ($optedOut)
        <x-confirm :confirmation="$stop" />
    @endunless

    <p class="text-sm text-muted">Your {{ $giver }} sees "Opted out" next to your initials and {{ $giver === 'building' ? 'number' : 'staff number' }}, and nothing else. Each time you stop or start, we record when you did it.</p>
</div>
</x-app-shell>
