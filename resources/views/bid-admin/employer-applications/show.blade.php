@php
    use App\Models\EmployerApplication;
    use App\Support\Confirmations;

    $input = 'block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $a = $application;
    $open = $a->status === EmployerApplication::APPLIED;
@endphp
<x-app-shell :title="$a->organization_name.' · Employer Applications'" active="employer-applications">
<div class="admin-desk space-y-12">
    <header>
        <p class="mb-4"><a href="{{ route('bid-admin.employer-applications') }}" class="tap-target {{ $link }}"><span aria-hidden="true">←</span> All employer applications</a></p>
        <x-station-sign as="p">Employer application</x-station-sign>
        <h1 class="page-title">{{ $a->organization_name }}</h1>
        <p class="mt-4 flex flex-wrap items-center gap-2"><x-badge :wrap="true">{{ $a->statusLabel() }}</x-badge></p>
        <p class="mt-3 max-w-[52rem] text-sm text-muted">{{ EmployerApplication::APPLICANT_LABEL }}</p>
        @unless ($decide)
            <p id="application-read-only" class="ledger-note mt-4 max-w-[52rem] text-sm"><span class="font-semibold">Read-only.</span> Only this district's BID admin or the platform admin decides employer applications.</p>
        @endunless
    </header>

    @include('invitations.partials.new-link')

    <div class="grid gap-x-10 gap-y-12 lg:grid-cols-2">
        <section aria-labelledby="facts-heading" class="rule-heavy">
            <h2 id="facts-heading" class="stop-subtitle">What they told us</h2>
            <dl class="mt-4 grid gap-x-6 gap-y-3 border-t border-ink pt-3 sm:grid-cols-[max-content_1fr]">
                <dt class="text-muted">District</dt><dd>{{ $a->district->name }}</dd>
                <dt class="text-muted">Office</dt><dd>{{ $a->office_address }}</dd>
                <dt class="text-muted">About how many staff</dt><dd class="tabular">{{ number_format($a->headcount) }}</dd>
                <dt class="text-muted">Attested by</dt><dd>{{ $a->contact_name }}, {{ $a->contact_title }}</dd>
                <dt class="text-muted">Work email</dt><dd>@if ($seesEmail)<x-breakable :value="$a->contact_email" />@else{{ $a->maskedEmail() }}@endif</dd>
                <dt class="text-muted">Ticked</dt><dd>{{ \App\Http\Controllers\Employers\ApplyController::PROTOTYPE_ACK }}; {{ \App\Http\Controllers\Employers\ApplyController::AUTHORITY_ACK }}</dd>
                <dt class="text-muted">Terms version shown</dt><dd class="tabular">{{ $a->terms_version }}</dd>
                <dt class="text-muted">Applied</dt><dd class="tabular">{{ $a->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }} (DC time)</dd>
            </dl>
            <p class="mt-3 text-sm text-muted">Nobody checked who they are: the address check is the only automatic check, and no AI is asked anything.</p>
        </section>
        <section aria-labelledby="where-heading" class="rule-heavy">
            <h2 id="where-heading" class="stop-subtitle">Where the office is</h2>
            @if ($a->latitude !== null)
                <p id="where-summary" class="mt-2 font-semibold text-ok">Inside the {{ $a->district->name }}: DC matched "{{ $a->matched_address }}".</p>
                <div class="mt-3"><x-district-map :map="$map" :pins="$pins" labelled-by="where-summary" /></div>
            @endif
        </section>
    </div>

    <section aria-labelledby="decide-heading" class="decision-panel p-5 sm:p-6">
        <h2 id="decide-heading" class="stop-subtitle">Decide</h2>
        @if ($open)
            <fieldset class="contents" @disabled(! $decide)>
                <div class="mt-4 grid gap-6 md:grid-cols-2">
                    @php $approveThis = Confirmations::approveEmployerApplication($a); @endphp
                    <form method="POST" action="{{ route('bid-admin.employer-applications.approve', $a) }}" data-busy="Approving…" class="space-y-3" id="{{ $approveThis->formId() }}">
                        @csrf
                        <x-error-summary bag="approve" :fields="['reason' => ['Reason to approve', 'approve-reason']]" />
                        <x-field name="reason" id="approve-reason" label="Reason to approve" hint="They see this." :error="$errors->approve->first('reason') ?: null">
                            <textarea id="approve-reason" name="reason" rows="2" required minlength="5" maxlength="1000" class="{{ $input }}"></textarea>
                        </x-field>
                        <x-button type="submit" :disabled="! $decide" data-confirm="{{ $approveThis->dialogId() }}">Approve</x-button>
                    </form>
                    <x-confirm :confirmation="$approveThis" />
                    @php $declineThis = Confirmations::declineEmployerApplication($a); @endphp
                    <form method="POST" action="{{ route('bid-admin.employer-applications.decline', $a) }}" data-busy="Declining…" class="space-y-3" id="{{ $declineThis->formId() }}">
                        @csrf
                        <x-error-summary bag="decline" :fields="['reason' => ['Reason to decline', 'decline-reason']]" />
                        <x-field name="reason" id="decline-reason" label="Reason to decline" hint="They see this." :error="$errors->decline->first('reason') ?: null">
                            <textarea id="decline-reason" name="reason" rows="2" required minlength="5" maxlength="1000" class="{{ $input }}"></textarea>
                        </x-field>
                        <x-button type="submit" variant="secondary" :disabled="! $decide" data-confirm="{{ $declineThis->dialogId() }}">Decline</x-button>
                    </form>
                    <x-confirm :confirmation="$declineThis" />
                </div>
            </fieldset>
        @else
            <p class="mt-4 text-muted" data-decided>
                @switch($a->status)
                    @case(EmployerApplication::DECLINED) Declined: {{ $a->decline_reason }} @break
                    @case(EmployerApplication::APPROVED) Approved: {{ $a->employer?->name }} is created. Waiting for its first HR admin to set up a sign-in. @break
                    @default Approved, and its first HR admin has signed in. @break
                @endswitch
            </p>
        @endif
    </section>

    <section aria-labelledby="history-heading" class="rule-heavy space-y-3">
        <h2 id="history-heading" class="stop-subtitle">Every step</h2>
        <x-rtable label="Employer application steps table">
            <table data-rtable="stack" class="w-full text-left">
                <caption class="sr-only">Every step of this application, oldest first</caption>
                <thead class="border-b border-line/70 text-sm text-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 font-semibold sm:px-6">When (DC time)</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Step</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Who</th>
                        <th scope="col" class="px-5 py-3 font-semibold">Why</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line/70">
                    @foreach ($a->events as $event)
                        <tr data-application-event>
                            <td data-primary class="px-5 py-3 whitespace-nowrap [font-variant-numeric:tabular-nums] sm:px-6">{{ $event->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }}</td>
                            <td data-label="Step" class="px-5 py-3">{{ $event->to_status === EmployerApplication::DECLINED ? 'Declined' : (EmployerApplication::STEPS[$event->to_status] ?? $event->to_status) }}</td>
                            <td data-label="Who" class="px-5 py-3">{{ $event->actorLabel() === 'You (the applicant)' ? 'Applicant' : $event->actorLabel() }}</td>
                            <td data-label="Why" class="px-5 py-3">{{ $event->reason }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
    </section>
</div>
</x-app-shell>
