{{-- ResolveMembership: every membership of this login was revoked, so it was
     signed out on this request (ADR 0047). --}}
<x-guest-shell title="Access ended">
    <h1 class="guest-title">Your access has ended</h1>
    <p class="mt-2 text-muted">
        You were signed out because your sign-in is no longer linked to any organization.
        If you think this is a mistake, contact the person who added you or Local Goods.
    </p>
    <div class="mt-6 flex flex-col gap-3">
        <x-button :href="route('contact')" size="lg" class="w-full">Contact Local Goods</x-button>
        <x-button :href="route('home')" variant="secondary" size="lg" class="w-full">Go to the public site</x-button>
    </div>
</x-guest-shell>
