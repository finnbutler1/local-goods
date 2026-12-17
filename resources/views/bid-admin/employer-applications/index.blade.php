@php
    use App\Models\EmployerApplication;

    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $input = 'block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary';
    $tone = fn (EmployerApplication $a) => match ($a->status) {
        EmployerApplication::APPROVED, EmployerApplication::ACTIVE => 'ok',
        EmployerApplication::DECLINED => 'neutral',
        default => 'hold',
    };
    $inSandbox = \App\Services\Sandbox\Sandbox::active();
@endphp

<x-app-shell title="Employer Applications" active="employer-applications">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">Applications</x-station-sign>
        <h1 class="page-title">Employer Applications</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">Employers asking to join</p>
        <p class="page-lede">
            @if ($inSandbox)
                In this sandbox, play a new employer with Sign up as a new employer. For each application,
            @else
                Employers with an office inside the district apply on the employer sign-up form. For each one,
            @endif
            check the office is right and approve or decline with a reason they will see. Approving creates the employer and an
            invite for their first HR admin. No AI is asked anything. Nothing can be bought or given until an HR admin accepts the employer terms.
        </p>
        <p class="mt-4 max-w-[52rem] text-sm text-muted">{{ EmployerApplication::APPLICANT_LABEL }}</p>
        @if ($inSandbox)
            <p class="mt-6"><x-button :href="route('sandbox.employers.apply')" variant="secondary" data-sandbox-employer-apply>Sign up as a new employer</x-button></p>
        @endif
    </header>

    @if ($noBid)
        <p class="ledger-note" data-no-bid-partner>This district has no BID partner yet, so only the platform admin reviews its employer applications.</p>
    @else
        <p class="rule-top flex items-baseline gap-3 text-lg"><span class="money text-5xl">{{ $waiting }}</span> waiting for a decision.</p>
    @endif

    @if ($platform)
        <nav aria-label="Filter by district" class="flex flex-wrap gap-x-5 gap-y-2" data-application-filter>
            <a href="{{ route('bid-admin.employer-applications') }}" class="tap-target {{ $link }}" @if (! $only) aria-current="page" @endif>All districts</a>
            @foreach ($districts as $d)
                <a href="{{ route('bid-admin.employer-applications', ['only' => $d->slug]) }}" class="tap-target {{ $link }}" @if ($only?->is($d)) aria-current="page" @endif>{{ $d->name }}{{ $d->is_demo ? ' (demo)' : '' }}</a>
            @endforeach
        </nav>
    @endif

    @if ($applications->isEmpty())
        @unless ($noBid)<p class="ledger-note text-muted">No employer applications yet.</p>@endunless
    @else
        <x-rtable sticky label="Employer applications table" class="-mt-4">
            <table data-rtable="stack" class="w-full text-left">
                <caption class="sr-only">Employer applications, waiting first</caption>
                <thead class="border-b border-line/70 text-sm text-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 font-semibold sm:px-6">Organization</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Status</th>
                        @if ($platform)<th scope="col" class="px-5 py-3 font-semibold">District</th>@endif
                        <th scope="col" class="px-5 py-3 font-semibold">Office</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Applied (DC time)</th>
                        <th scope="col" class="px-5 py-3 font-semibold"><span class="sr-only">Open</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line/70">
                    @foreach ($applications as $application)
                        <tr class="card-link" data-employer-application-row="{{ $application->status }}">
                            <td data-primary class="px-5 py-3 sm:px-6">
                                <span class="font-semibold">{{ $application->organization_name }}</span>
                                <span class="block text-sm text-muted">About {{ number_format($application->headcount) }} staff</span>
                            </td>
                            <td data-label="Status" class="px-5 py-3"><x-badge :tone="$tone($application)" :wrap="true">{{ $application->statusLabel() }}</x-badge></td>
                            @if ($platform)<td data-label="District" class="px-5 py-3">{{ $application->district->name }}</td>@endif
                            <td data-label="Office" class="px-5 py-3">{{ $application->office_address }}</td>
                            <td data-label="Applied" class="px-5 py-3 whitespace-nowrap [font-variant-numeric:tabular-nums]">{{ $application->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y') }}</td>
                            <td data-label="" class="px-5 py-3"><a href="{{ route('bid-admin.employer-applications.show', $application) }}" class="stretched-link tap-target {{ $link }}">Open<span class="sr-only"> {{ $application->organization_name }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
    @endif

    @if ($platform && ! $inSandbox)
        <section id="signup-districts" aria-labelledby="signup-heading" class="rule-heavy space-y-6">
            <h2 id="signup-heading" class="stop-subtitle">Which districts take employer sign-ups</h2>
            <p class="max-w-[52rem] text-muted">
                Only a real district you open here is offered on the sign-up form, and only while the form is switched on
                ({{ \App\Http\Middleware\EnsureEmployerSignupEnabled::enabled() ? 'it is on' : 'it is off' }}). Demo districts are never offered.
            </p>
            @php $real = $districts->where('is_demo', false); @endphp
            @if ($real->isEmpty())
                <p class="ledger-note text-muted" data-no-real-districts>There are no real districts yet.</p>
            @endif
            @foreach ($real as $d)
                @php $open = $d->employer_signup_opened_at !== null; $mine = (string) old('signup_district') === (string) $d->id; @endphp
                <form method="POST" action="{{ route('bid-admin.employer-signup', $d) }}" data-busy="Saving…" class="grid max-w-[52rem] gap-3 border-t border-line pt-4" data-signup-district="{{ $d->slug }}">
                    @csrf
                    <input type="hidden" name="signup_district" value="{{ $d->id }}">
                    <input type="hidden" name="open" value="{{ $open ? 0 : 1 }}">
                    @if ($mine)
                        <x-error-summary bag="signup" :fields="['reason' => ['Reason', 'signup-reason-'.$d->id]]" />
                    @endif
                    <p><span class="font-semibold">{{ $d->name }}</span> · {{ $open ? 'Open since '.$d->employer_signup_opened_at->setTimezone(config('fraud.timezone'))->format('M j, Y') : 'Closed' }}{{ $d->bid ? '' : ' · no BID partner (you review its applications)' }}</p>
                    <x-field name="reason" id="signup-reason-{{ $d->id }}" label="Reason" hint="Kept in the log with your name and the time." :error="$mine ? ($errors->signup->first('reason') ?: null) : null">
                        <input id="signup-reason-{{ $d->id }}" name="reason" type="text" required minlength="5" maxlength="1000" class="{{ $input }}">
                    </x-field>
                    <div><x-button type="submit" variant="secondary">{{ $open ? 'Close to employer sign-up' : 'Open to employer sign-up' }}</x-button></div>
                </form>
            @endforeach
        </section>

        <section id="merchant-districts" aria-labelledby="merchant-districts-heading" class="rule-heavy space-y-6">
            <h2 id="merchant-districts-heading" class="stop-subtitle">Which districts take merchant applications</h2>
            <p class="max-w-[52rem] text-muted">
                The public <a href="{{ route('apply') }}" class="font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover">Apply to join</a>
                form offers only the districts open here; with one open, it shows no choice. Demo districts can be open too.
            </p>
            @foreach ($districts as $d)
                @php $open = $d->merchant_applications_opened_at !== null; $mine = (string) old('merchant_district') === (string) $d->id; @endphp
                <form method="POST" action="{{ route('bid-admin.merchant-signup', $d) }}" data-busy="Saving…" class="grid max-w-[52rem] gap-3 border-t border-line pt-4" data-merchant-district="{{ $d->slug }}">
                    @csrf
                    <input type="hidden" name="merchant_district" value="{{ $d->id }}">
                    <input type="hidden" name="open" value="{{ $open ? 0 : 1 }}">
                    @if ($mine)
                        <x-error-summary bag="merchant-signup" :fields="['reason' => ['Reason', 'merchant-reason-'.$d->id]]" />
                    @endif
                    <p><span class="font-semibold">{{ $d->name }}</span>{{ $d->is_demo ? ' (demo)' : '' }} · {{ $open ? 'Open since '.$d->merchant_applications_opened_at->setTimezone(config('fraud.timezone'))->format('M j, Y') : 'Closed' }}{{ $d->bid ? '' : ' · no BID partner (you review its applications)' }}</p>
                    <x-field name="reason" id="merchant-reason-{{ $d->id }}" label="Reason" hint="Kept in the log with your name and the time." :error="$mine ? ($errors->getBag('merchant-signup')->first('reason') ?: null) : null">
                        <input id="merchant-reason-{{ $d->id }}" name="reason" type="text" required minlength="5" maxlength="1000" class="{{ $input }}">
                    </x-field>
                    <div><x-button type="submit" variant="secondary">{{ $open ? 'Close to merchant applications' : 'Open to merchant applications' }}</x-button></div>
                </form>
            @endforeach
        </section>
    @endif
</div>
</x-app-shell>
