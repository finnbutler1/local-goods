{{-- ResolveMembership: the page belongs to another of this login's
     memberships (ADR 0047 step 5). Shows nothing of the page itself. --}}
<x-guest-shell title="Switch to Open This Page">
    <h1 class="guest-title">Switch to open this page</h1>
    <p class="mt-2 text-muted">
        You're working as {{ $current->role->label() }} at {{ $current->organizationName() }}. This page is for
        {{ $memberships->count() === 1 ? 'your other access' : 'one of your other accesses' }}. Switch to open it:
    </p>
    <div class="mt-6">
        @include('auth.partials.membership-buttons', ['memberships' => $memberships, 'current' => null, 'label' => 'Switch to'])
    </div>
    <div class="mt-6 flex flex-col gap-3">
        <x-button :href="route('dashboard')" variant="secondary" size="lg" class="w-full">Stay as {{ $current->role->label() }}</x-button>
    </div>
</x-guest-shell>
