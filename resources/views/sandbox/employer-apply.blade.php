@php
    use App\Models\EmployerApplication;
    use App\Services\Sandbox\SandboxRoutes;
@endphp

<x-app-shell title="Sign Up as a New Employer" active="sandbox">
<div class="max-w-3xl space-y-8">
    @if ($application === null)
        <header>
            <x-station-sign as="p">Your sandbox</x-station-sign>
            <h1 class="page-title">Sign Up as a New Employer</h1>
            <p class="page-lede text-muted">
                Play an employer with an office in the {{ $district->name }}. Make one up: it stays in this sandbox and is deleted with it.
                Use a real DC address inside the district (like 1700 K St NW). The BID admin approves it, then you set up the HR admin
                sign-in in this browser and accept the employer terms. No AI is asked anything.
            </p>
        </header>
        <x-card as="section" aria-labelledby="form-heading">
            <h2 id="form-heading" class="font-display text-xl font-extrabold">The organization</h2>
            <form method="POST" action="{{ route('sandbox.employers.apply.store') }}" data-busy="Sending the application…" class="mt-6 grid gap-6" novalidate>
                @csrf
                <x-request-key action="sandbox-employer" />
                <x-error-summary prefix="employer-" :others="true" :fields="['organization_name' => 'Organization name', 'office_address' => 'Office address in DC', 'headcount' => 'How many people work there', 'contact_name' => 'Your full name', 'contact_title' => 'Your job title', 'prototype' => 'Prototype acknowledgement', 'authority' => 'Authority to act']" />
                @include('employers.apply.partials.fields', ['districts' => null, 'askEmail' => false])
                <p class="text-sm text-muted">In the sandbox the HR admin's email is made up for you (ending in @sandbox.invalid).</p>
                <div><x-button type="submit">Send the application</x-button></div>
            </form>
        </x-card>
    @else
        <div class="space-y-8" data-sandbox-employer-application>
            @include('employers.apply.partials.application', ['application' => $application, 'signInAction' => route('sandbox.employers.sign-in')])
            @if ($application->status === EmployerApplication::APPLIED)
                <x-card as="section" aria-labelledby="next-heading">
                    <h2 id="next-heading" class="text-xl font-semibold text-primary">Next, as the BID admin</h2>
                    <p class="mt-2">Open it in Employer Applications and approve or decline it with a reason. Then come back here with Sign up as a new employer.</p>
                    <form method="POST" action="{{ route('sandbox.role') }}" data-busy="Opening…" class="mt-4">
                        @csrf
                        <input type="hidden" name="role" value="bid_admin">
                        <input type="hidden" name="step" value="{{ SandboxRoutes::EMPLOYER_JOIN_STEP }}">
                        <x-button type="submit">Go as BID admin: Employer Applications</x-button>
                    </form>
                </x-card>
            @endif
        </div>
    @endif
</div>
</x-app-shell>
