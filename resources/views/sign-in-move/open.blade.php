{{-- The link in a move by Local Goods lands here (ADR 0061). Like invites: the part after # is posted, never in a URL. --}}
<x-guest-shell title="Move your sign-in">
    <h1 class="guest-title">Move your sign-in</h1>
    <p class="mt-2 text-muted" aria-live="polite">If nothing happens, paste the whole link from the email here.</p>

    <form method="POST" action="{{ route('sign-in-move.open') }}" data-invite-link data-busy="Opening…" class="print-hide mt-6 space-y-3">
        @csrf
        <x-field name="link" id="change-link" label="The link from the email">
            <input id="change-link" name="link" type="text" required maxlength="500" autocomplete="off" value="" class="block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2 font-mono">
        </x-field>
        <x-button type="submit">Open</x-button>
    </form>
</x-guest-shell>
