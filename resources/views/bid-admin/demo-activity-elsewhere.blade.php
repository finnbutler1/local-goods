{{-- ADR 0047 step 2: the demo activity generator acts only in the demo
     district, so another district's BID admin sees this instead of it. --}}
<x-app-shell title="Demo Activity" active="demo-activity" :context="$district->name">
<div class="admin-desk space-y-8">
    <header>
        <x-station-sign as="p">Generated demo activity</x-station-sign>
        <h1 class="page-title">Demo Activity</h1>
        <p class="page-lede" data-demo-activity-elsewhere>
            Demo activity runs in the demo district only. Nothing is generated in {{ $district->name }}.
        </p>
    </header>
</div>
</x-app-shell>
