{{-- ResolveMembership: signed in, but no active membership for this page's
     organization (ADR 0047). Shows nothing of any organization. --}}
<x-guest-shell title="Not linked yet">
    <h1 class="guest-title">You're not linked to an organization yet</h1>
    <p class="mt-2 text-muted">
        Your sign-in works, but it isn't linked to an organization (Local Goods, a district, an employer or a shop) for this page, so there is nothing to show here.
        Ask the person who set up your account to add you, or contact Local Goods.
    </p>
    <div class="mt-6 flex flex-col gap-3">
        <x-button :href="route('contact')" size="lg" class="w-full">Contact Local Goods</x-button>
        <x-button :href="route('account')" variant="secondary" size="lg" class="w-full">Your account</x-button>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <x-button type="submit" variant="secondary" size="lg" class="w-full">Log out</x-button>
        </form>
    </div>
</x-guest-shell>
