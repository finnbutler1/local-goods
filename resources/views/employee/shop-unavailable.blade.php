{{-- The same page for a shop that closed, paused, is in another district or never was: it says nothing about which. --}}
<x-app-shell title="Shop Not Available" active="explore" :balance="$balance">
<p class="pb-3"><a href="{{ route('explore') }}" data-back-to-explore class="tap-target font-semibold text-primary underline underline-offset-4">‹ Explore</a></p>
<h1 class="page-title">This shop isn't available</h1>
@if ($why) <p role="alert" class="mt-3 max-w-2xl font-semibold text-hold">{{ $why }}</p> @endif
<p class="mt-3 max-w-2xl">You can't spend credits here right now. Your credits are still yours.</p>
<x-button :href="route('explore')" class="mt-6">See shops you can use</x-button>
</x-app-shell>
