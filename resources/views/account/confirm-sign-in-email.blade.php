{{-- The link to a new address lands here (ADR 0061). The part after # is posted by resources/js/app.js,
     only when signed in: signed out, nothing is sent and the link still works afterwards. --}}
@if ($signedIn)
<x-guest-shell title="Confirm your email address">
    <h1 class="guest-title">Confirm your email address</h1>
    <p class="mt-2 text-muted" aria-live="polite">If nothing happens, paste the whole link from the email here.</p>

    <form method="POST" action="{{ route('sign-in-email.confirm.store') }}" data-invite-link data-busy="Opening…" class="print-hide mt-6 space-y-3">
        @csrf
        <x-field name="link" id="change-link" label="The link from the email">
            <input id="change-link" name="link" type="text" required maxlength="500" autocomplete="off" value="" class="block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2 font-mono">
        </x-field>
        <x-button type="submit">Open</x-button>
    </form>
</x-guest-shell>
@else
<x-guest-shell title="Log in first">
    <h1 class="guest-title">Log in first</h1>
    <p class="mt-2 text-muted">Log in to your wallet in this browser, with the email and password you use now. Then open the link from the email again.</p>
    <x-button :href="route('login')" class="mt-6">Go to login</x-button>
</x-guest-shell>
@endif
