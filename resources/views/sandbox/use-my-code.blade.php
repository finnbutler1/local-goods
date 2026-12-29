{{-- Sandbox only (ADR 0059): one browser can't scan its own screen. The same lookup as typing the code. --}}
@if (\App\Services\Sandbox\Sandbox::active())
    @if (app(\App\Services\PayCodes::class)->newestLiveAt($merchant))
        <form method="POST" action="{{ route('merchant.pay-code.mine') }}" data-busy="Checking the code…" data-use-my-code data-counter-leaves class="rounded-xl border-2 border-dashed border-edge p-3">
            @csrf
            @if ($counter ?? false) <input type="hidden" name="counter" value="1"> @endif
            <x-button type="submit" variant="accent" class="w-full">Use the code I just made</x-button>
            <p class="mt-1.5 text-sm text-muted">Only in Try it yourself, because you have one screen. A real shop scans the customer's phone.</p>
        </form>
    @endif
@endif
