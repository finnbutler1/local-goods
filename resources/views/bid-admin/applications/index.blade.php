@php
    use App\Models\MerchantApplication;

    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $tone = fn (MerchantApplication $a) => match ($a->status) {
        MerchantApplication::LIVE, MerchantApplication::BID_APPROVED, MerchantApplication::STRIPE_ONBOARDING => 'ok',
        MerchantApplication::DECLINED => 'neutral',
        default => 'hold',
    };
    // Inside a sandbox (ADR 0045 addendum) shops apply on the sandbox's own form; the public one isn't part of it.
    $inSandbox = \App\Services\Sandbox\Sandbox::active();
    // The sandbox's Apply to join places every new shop in the demo district (ADR 0047 step 9 changes that).
    $joinDistrict = $inSandbox ? \App\Support\CurrentOrganization::demoDistrict() : null;
    $joinsHere = $joinDistrict !== null && $joinDistrict->is(app(\App\Support\CurrentOrganization::class)->pageDistrict());
@endphp

<x-app-shell title="Merchant Applications" active="applications" context="Golden Triangle BID · Washington, DC">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Applications</x-station-sign>
        <h1 class="page-title">Merchant Applications</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">Shops asking to join</p>
        <p class="page-lede">
            @if ($inSandbox)
                Independent shops apply on an Apply to join page. In this sandbox, play one with Apply as a new shop. For each one,
            @else
            Independent shops apply on the public <a href="{{ route('apply') }}" class="{{ $link }}">Apply to join</a> page. For each one,
            @endif
            run the eligibility check (address and AI suggestion), then approve or decline with a reason the shop will see.
            The AI never decides.
        </p>
        <p class="mt-4 max-w-[52rem] text-sm text-muted">{{ MerchantApplication::APPLICANT_LABEL }} Shops become participants only once approved and set up with Stripe.</p>
        @if ($inSandbox && $joinsHere)
            <p class="mt-6"><x-button :href="route('sandbox.apply')" variant="secondary" data-sandbox-apply>Apply as a new shop</x-button></p>
        @elseif ($inSandbox)
            <p class="mt-6 font-semibold" data-sandbox-apply-elsewhere>In the sandbox, new shops join {{ $joinDistrict?->name }} only.</p>
        @endif
    </header>

    <p class="rule-top flex items-baseline gap-3 text-lg"><span class="money text-5xl">{{ $waiting }}</span> waiting for the BID.</p>

    @if ($applications->isEmpty())
        <p class="ledger-note text-muted">No applications yet.@unless ($inSandbox) Shops apply at <a href="{{ route('apply') }}" class="{{ $link }}">/apply</a>.@endunless</p>
    @else
        <x-rtable sticky label="Applications table" class="-mt-4">
            <table data-rtable="stack" class="w-full text-left">
                <caption class="sr-only">Applications, waiting first</caption>
                <thead class="border-b border-line/70 text-sm text-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 font-semibold sm:px-6">Shop</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Status</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Address</th>
                        <th scope="col" class="px-5 py-3 font-semibold">AI suggestion</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Applied (DC time)</th>
                        <th scope="col" class="px-5 py-3 font-semibold"><span class="sr-only">Open</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line/70">
                    @foreach ($applications as $application)
                        <tr class="card-link" data-application-row="{{ $application->status }}">
                            <td data-primary class="px-5 py-3 sm:px-6">
                                <span class="font-semibold">{{ $application->business_name }}</span>
                                <span class="block text-sm text-muted">{{ $application->categoryLabel() }}</span>
                                @if ($application->is_sample) <x-badge :wrap="true">{{ MerchantApplication::SAMPLE_LABEL }}</x-badge> @endif
                            </td>
                            <td data-label="Status" class="px-5 py-3"><x-badge :tone="$tone($application)" :wrap="true">{{ $application->statusLabel() }}</x-badge></td>
                            <td data-label="Address" class="px-5 py-3">
                                {{ $application->address }}
                                <span class="block text-sm text-muted">{{ match ($application->inside_district) { true => 'Inside the district', false => 'Outside the district', default => $application->status === MerchantApplication::APPLIED ? 'Not checked yet' : 'Not found' } }}</span>
                            </td>
                            <td data-label="AI suggestion" class="px-5 py-3">{{ $application->ai_classification ? str_replace('_', ' ', ucfirst($application->ai_classification)) : 'Not asked yet' }}</td>
                            <td data-label="Applied" class="px-5 py-3 whitespace-nowrap [font-variant-numeric:tabular-nums]">{{ $application->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y') }}</td>
                            <td data-label="" class="px-5 py-3"><a href="{{ route('bid-admin.applications.show', $application) }}" class="stretched-link tap-target {{ $link }}">Open<span class="sr-only"> {{ $application->business_name }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
    @endif
</div>
</x-app-shell>
