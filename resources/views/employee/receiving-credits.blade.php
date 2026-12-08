{{-- Receiving credits (ADR 0046): the employee's own choice. No reason is asked for. --}}
@php
    $readOnly = auth()->user()->isReadOnly();
    $optedOut = $employee->hasOptedOutOfCredits();
    $stop = \App\Support\Confirmations::stopReceivingCredits();
@endphp

<x-app-shell title="Receiving Credits" active="employee.credits">
<div class="max-w-2xl space-y-6">
    <header>
        <x-station-sign as="p">Your account</x-station-sign>
        <h1 class="page-title">Receiving Credits</h1>
        <p class="page-lede text-muted">You choose whether your employer can give you credits. You don't need to give a reason.</p>
    </header>

    <x-card as="section" aria-labelledby="receiving-heading" data-receiving-credits="{{ $optedOut ? 'off' : 'on' }}">
        <h2 id="receiving-heading" class="text-2xl font-semibold text-primary">
            {{ $optedOut ? 'You have stopped receiving credits' : 'You receive credits' }}
        </h2>

        @if ($optedOut)
            <p class="mt-3">Since {{ $employee->credits_opted_out_at->setTimezone(config('fraud.timezone'))->format('F j, Y') }}, your employer can't give you credits.</p>
        @else
            <p class="mt-3">Your employer can give you credits, for example your monthly allowance or a birthday credit.</p>
        @endif
        <p class="mt-2">Credits already in your wallet stay yours either way, and you can still spend them. They never expire.</p>

        @if ($readOnly)
            <p id="read-only-note" class="mt-4 text-sm text-muted">Read-only: judges can't change anyone's setting.</p>
        @endif

        <form method="POST" action="{{ route('employee.credits.update') }}" class="mt-5"
              data-busy="{{ $optedOut ? 'Starting…' : 'Stopping…' }}"
              @unless ($optedOut) id="{{ $stop->formId() }}" @endunless>
            @csrf
            <input type="hidden" name="receive" value="{{ $optedOut ? '1' : '0' }}">
            @if ($optedOut)
                <x-button type="submit" class="max-sm:w-full" :disabled="$readOnly" :aria-describedby="$readOnly ? 'read-only-note' : null">Start receiving credits again</x-button>
            @else
                <x-button type="submit" variant="secondary" class="max-sm:w-full" data-confirm="{{ $stop->dialogId() }}" :disabled="$readOnly" :aria-describedby="$readOnly ? 'read-only-note' : null">Stop receiving credits</x-button>
            @endif
        </form>
    </x-card>

    @unless ($optedOut)
        <x-confirm :confirmation="$stop" />
    @endunless

    <p class="text-sm text-muted">Your employer sees "Opted out" next to your initials and staff number, and nothing else. Each time you stop or start, we record when you did it.</p>
</div>
</x-app-shell>
