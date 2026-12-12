{{--
    The employer terms step (ADR 0047 step 8). Pending: the summary, then full name, job title and
    "I can act for this organization". Accepted: one line saying who accepted which version, when.
    Seeded demo employers aren't asked ($termsRequired false): nothing is shown.
--}}
@php
    use App\Http\Controllers\Employer\TermsController;
    use App\Services\Employers\EmployerTerms;
    use App\Support\EmployerPlatformFee;

    $input = 'block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 focus-visible:border-primary';
    $termsLink = 'font-semibold text-primary underline decoration-accent decoration-2 underline-offset-4 hover:decoration-primary';
@endphp
@if ($termsPending)
    <section id="terms" aria-labelledby="terms-heading" class="scroll-mt-24 rounded-2xl border-[3px] border-hold bg-hold-bg p-5 sm:p-6" data-terms-step>
        <h2 id="terms-heading" class="text-2xl font-extrabold tracking-tight">Accept the employer terms</h2>
        <p id="terms-note" class="mt-2 font-semibold">{{ EmployerTerms::message($employer) }}</p>
        <ul class="mt-4 list-disc space-y-1.5 pl-5" data-terms-summary>
            <li>Local Goods is a prototype. Payments run in Stripe test mode: no real money is charged or paid out.</li>
            <li>Fees: {{ EmployerPlatformFee::status() }}. Credits you buy go to your staff to spend.</li>
            <li>{{ \App\Http\Controllers\Employers\ApplyController::BID_SEES }} They see the same counts and totals as on their impact page, never employee names.</li>
            <li>Accept only if you can act for {{ $employer->name }}. You can stop at any time: remove people's access, ask for unspent credits back, or email us.</li>
        </ul>
        <p class="mt-3 text-sm">Version {{ EmployerTerms::version() }}. Read them in full in the <a href="{{ route('terms') }}#employers" class="{{ $termsLink }}">Terms</a>.</p>
        <form method="POST" action="{{ route('employer.terms.accept') }}" data-busy="Accepting…" class="mt-5 grid max-w-xl gap-4">
            @csrf
            <x-error-summary bag="terms" prefix="terms-" :fields="['full_name' => 'Your full name', 'job_title' => 'Your job title', 'authority' => 'Authority to act']" />
            <fieldset @disabled($readOnly) class="contents">
                <x-field name="full_name" id="terms-full_name" label="Your full name" :error="$errors->terms->first('full_name') ?: null">
                    <input id="terms-full_name" name="full_name" type="text" required maxlength="120" autocomplete="name" value="{{ old('full_name') }}" class="{{ $input }}">
                </x-field>
                <x-field name="job_title" id="terms-job_title" label="Your job title" :error="$errors->terms->first('job_title') ?: null">
                    <input id="terms-job_title" name="job_title" type="text" required maxlength="120" autocomplete="organization-title" value="{{ old('job_title') }}" class="{{ $input }}">
                </x-field>
                <div>
                    <label class="flex min-h-11 items-center gap-3 font-semibold">
                        <input id="terms-authority" type="checkbox" name="authority" value="1" required class="size-5 accent-primary" @checked(old('authority'))
                               @if ($errors->terms->has('authority')) aria-invalid="true" aria-describedby="terms-authority-error" @endif>
                        {{ TermsController::AUTHORITY }}
                    </label>
                    @if ($errors->terms->has('authority'))<p id="terms-authority-error" class="mt-1 flex items-center gap-1.5 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span>{{ $errors->terms->first('authority') }}</p>@endif
                </div>
                <div><x-button type="submit" :aria-describedby="$readOnly ? 'read-only-note' : null">Accept the employer terms</x-button></div>
            </fieldset>
        </form>
    </section>
@elseif ($termsRequired && $termsLatest)
    <p id="terms" class="ledger-note text-sm" data-terms-accepted>
        Employer terms version {{ $termsLatest->terms_version }} accepted by {{ $termsLatest->accepted_by_name }}, {{ $termsLatest->accepted_by_title }},
        on {{ $termsLatest->accepted_at->setTimezone(config('fraud.timezone'))->format('F j, Y') }}. <a href="{{ route('terms') }}#employers" class="{{ $termsLink }}">Read the terms</a>.
    </p>
@endif
