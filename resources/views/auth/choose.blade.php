{{-- "Choose where to go" (ADR 0047 §5): a login with more than one active
     membership picks one. The choice is kept for this sign-in only. --}}
<x-guest-shell title="Choose Where to Go">
    <h1 class="guest-title">Choose where to go</h1>
    <p class="mt-2 text-muted" id="choose-explainer">
        Your sign-in belongs to more than one organization. Pick where you want to work; you can switch any time from the Account menu.
    </p>
    <div class="mt-6" aria-describedby="choose-explainer">
        @include('auth.partials.membership-buttons', ['memberships' => $memberships, 'current' => $current])
    </div>
    <form method="POST" action="{{ route('logout') }}" class="mt-8">
        @csrf
        <x-button type="submit" variant="secondary" size="lg" class="w-full">Log out</x-button>
    </form>
</x-guest-shell>
