{{-- One-click unsubscribe from an optional email (ADR 0047 step 10). --}}
<x-guest-shell title="Email updates">
    <h1 class="guest-title">Email updates</h1>
    @if ($done)
        <p role="status" class="mt-5 rounded-2xl border-2 border-ok bg-ok-bg p-4 font-semibold text-ok" data-unsubscribed>
            Done: we won't send you emails about “{{ $category->label() }}” any more.
        </p>
        <p class="mt-4 text-muted">You'll still get invite links, password reset links and replies to messages you sent us. If you have an account, you can turn these emails back on from Your account.</p>
    @else
        <p class="mt-2 text-muted">Stop emails about “{{ $category->label() }}”? {{ $category->description() }}</p>
        <form method="POST" action="{{ $action }}" data-busy="Saving…" class="print-hide mt-6">
            @csrf
            <x-button type="submit">Unsubscribe</x-button>
        </form>
        <p class="mt-4 text-sm text-muted">You'll still get invite links, password reset links and replies to messages you sent us.</p>
    @endif
</x-guest-shell>
