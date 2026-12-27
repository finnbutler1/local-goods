{{-- RequireTwoStepSignIn (ADR 0056): a shared demo login or a reviewer that has real staff access. --}}
<x-guest-shell title="This login can't be used here">
    <h1 class="guest-title">This login can't be used here</h1>
    <p class="mt-2 text-muted">You were signed out. This is a shared demo login or a reviewer account, and it was given access to something that isn't part of the demo. Those accounts can't use two-step sign-in, so they can't open it. Local Goods needs to remove that access.</p>
    <div class="mt-6 flex flex-col gap-3">
        <x-button :href="route('contact')" size="lg" class="w-full">Contact Local Goods</x-button>
        <x-button :href="route('home')" variant="secondary" size="lg" class="w-full">Go to the public site</x-button>
    </div>
</x-guest-shell>
