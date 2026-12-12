{{-- An invite link lands here (ADR 0047 step 6). The part of the link after # never
     reaches the server; resources/js/app.js moves it into this form, clears it from
     the address bar and sends it. Without JavaScript, paste the link. --}}
<x-guest-shell title="Your invite">
    <h1 class="guest-title">Opening your invite…</h1>
    <p class="mt-2 text-muted" aria-live="polite">
        Someone at your organization sent you a link to join Local Goods. If nothing happens, paste the whole link here.
    </p>

    <form method="POST" action="{{ route('invite.open') }}" data-invite-link data-busy="Opening…" class="print-hide mt-6 space-y-3">
        @csrf
        <x-field name="link" id="invite-link" label="Your invite link">
            <input id="invite-link" name="link" type="text" required maxlength="500" autocomplete="off" value="" class="block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2 font-mono">
        </x-field>
        <x-button type="submit">Open</x-button>
    </form>
</x-guest-shell>
