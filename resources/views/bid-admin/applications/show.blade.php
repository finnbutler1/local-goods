@php
    use App\Models\MerchantApplication;
    use App\Services\Districts\ApplicantAnswers;
    use App\Services\Districts\Checks\ApplicationChecks;
    use App\Services\Districts\Checks\DcLicences;
    use App\Services\Districts\Checks\Duplicates;
    use App\Services\Districts\Checks\ReviewChecklist;
    use App\Services\Districts\MerchantApplications;

    $input = 'block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $a = $application;
    $unanswered = 'Not answered';
    $hidden = 'Hidden from reviewers';
    $canCheck = in_array($a->status, [MerchantApplication::APPLIED, MerchantApplication::ELIGIBILITY_CHECKED], true);
    $cannot = $a->status !== MerchantApplication::ELIGIBILITY_CHECKED ? null : ($a->inside_district !== true ? MerchantApplications::NEEDS_INSIDE : $blocked);
    $canApprove = $a->status === MerchantApplication::ELIGIBILITY_CHECKED && $cannot === null;
    $canDecline = in_array($a->status, [MerchantApplication::APPLIED, MerchantApplication::ELIGIBILITY_CHECKED], true);
    $confidenceWords = fn (float $c) => $c >= 0.9 ? 'high' : ($c >= 0.7 ? 'medium' : 'low');
@endphp

<x-app-shell :title="$a->business_name.' · Merchant Applications'" active="applications">
<div class="admin-desk space-y-12">
    <header>
        <p class="mb-4"><a href="{{ route('bid-admin.applications') }}" class="tap-target {{ $link }}"><span aria-hidden="true">←</span> All applications</a></p>
        <x-station-sign as="p">Application</x-station-sign>
        <h1 class="page-title">{{ $a->business_name }}</h1>
        <p class="mt-4 flex flex-wrap items-center gap-2">
            <x-badge :wrap="true">{{ $a->statusLabel() }}</x-badge>
            @if ($a->is_sample) <x-badge :wrap="true">{{ MerchantApplication::SAMPLE_LABEL }}</x-badge> @endif
        </p>
        <p class="mt-3 max-w-[52rem] text-sm text-muted">{{ MerchantApplication::APPLICANT_LABEL }}</p>
        @unless ($decide)
            <p id="application-read-only" class="ledger-note mt-4 max-w-[52rem] text-sm"><span class="font-semibold">Read-only.</span> Only a BID admin or the platform admin checks and decides applications.</p>
        @endunless
    </header>

    <div class="grid gap-x-10 gap-y-12 lg:grid-cols-2">
        <section aria-labelledby="facts-heading" class="rule-heavy">
            <h2 id="facts-heading" class="stop-subtitle">What the shop told us</h2>
            <dl class="mt-4 grid gap-x-6 gap-y-3 border-t border-ink pt-3 sm:grid-cols-[max-content_1fr]">
                <dt class="text-muted">Trading name</dt><dd>{{ $a->business_name }}</dd>
                <dt class="text-muted">Legal name</dt><dd data-legal-name>{{ $a->legal_name === null ? $unanswered : ($seesEmail ? $a->legal_name : $hidden) }}</dd>
                <dt class="text-muted">License number</dt><dd>@if (! $a->applicant_name){{ $unanswered }}@elseif ($a->licence_number === null)Didn't have it with them @elseif ($seesEmail)<span class="tabular">{{ $a->licence_number }}</span>@else{{ $hidden }}@endif</dd>
                <dt class="text-muted">Address</dt><dd>{{ $a->address }}</dd>
                <dt class="text-muted">Category</dt><dd>{{ $a->categoryLabel() }}</dd>
                <dt class="text-muted">Applicant</dt><dd>@if (! $a->applicant_name){{ $unanswered }}@else{{ $seesEmail ? $a->applicant_name : $hidden }}, {{ lcfirst(ApplicantAnswers::ROLES[$a->applicant_role]) }}@endif</dd>
                <dt class="text-muted">Email</dt><dd>@if ($seesEmail)<x-breakable :value="$a->contact_email" />@else{{ $a->maskedEmail() }}@endif</dd>
                <dt class="text-muted">Phone</dt><dd class="tabular">{{ $a->phone === null ? $unanswered : ($seesEmail ? $a->phoneLabel() : $hidden) }}</dd>
                <dt class="text-muted">Locations</dt><dd>{{ $a->location_count ?? $unanswered }}</dd>
                @foreach (ApplicantAnswers::YES_NO as $key => $question)
                    <dt class="text-muted">{{ ApplicantAnswers::LABELS[$key] }}</dt><dd>{{ $a->$key === null ? $unanswered : ($a->$key ? 'Yes' : 'No') }}</dd>
                @endforeach
                @if (filled($a->independence_answer))
                    <dt class="text-muted">Their note</dt><dd class="max-w-prose whitespace-pre-line">{{ $a->independence_answer }}</dd>
                @endif
                <dt class="text-muted">Signed</dt><dd data-signed>@if ($statement)“{{ $statement->wording() }}” {{ $statement->signed_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }} (DC time)@else Not signed @endif</dd>
                @if ($a->previous && $a->previous->district_id === $a->district_id)
                    <dt class="text-muted">Applied before</dt><dd data-previous-application><a href="{{ route('bid-admin.applications.show', $a->previous) }}" class="{{ $link }}">Application #{{ $a->previous->id }}</a> was declined: {{ $a->previous->decline_reason }}</dd>
                @elseif ($a->previous_application_id)
                    <dt class="text-muted">Applied before</dt><dd>Yes, application #{{ $a->previous_application_id }}, which you can't open or which has been deleted.</dd>
                @endif
                <dt class="text-muted">Applied</dt><dd class="tabular">{{ $a->created_at->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') }} (DC time)</dd>
            </dl>
            <p class="mt-3 text-sm text-muted">Only the trading name, address and category are ever sent to the AI.</p>
        </section>

        <section aria-labelledby="where-heading" class="rule-heavy">
            <h2 id="where-heading" class="stop-subtitle">Where it is</h2>
            @if ($a->status === MerchantApplication::APPLIED)
                <p class="mt-2 text-muted">Not checked yet. Run the eligibility check to look the address up.</p>
            @elseif ($a->latitude === null)
                <p class="mt-2 font-semibold text-hold">Not found in DC's Master Address Repository, so it can't be approved. Check the address with the shop, or decline.</p>
            @else
                <p id="where-summary" class="mt-2 font-semibold {{ $a->inside_district ? 'text-ok' : 'text-hold' }}">
                    {{ $a->inside_district ? 'Inside' : 'Outside' }} the {{ $a->district->name }}: DC matched "{{ $a->matched_address }}".
                </p>
                <div class="mt-3"><x-district-map :map="$map" :pins="$pins" labelled-by="where-summary" /></div>
                @unless (\App\Services\Sandbox\Sandbox::active())
                    <p class="mt-2 text-sm text-muted"><a href="{{ route('district') }}" class="{{ $link }}">The full district map</a></p>
                @endunless
            @endif
        </section>
    </div>

    <section aria-labelledby="checks-heading" class="rule-heavy">
        <h2 id="checks-heading" class="stop-subtitle">Automatic checks</h2>
        @if (\App\Services\Sandbox\Sandbox::active())
            <p class="ledger-note mt-3 max-w-[52rem]" data-not-checked-in-sandbox><span class="font-semibold">Not checked in the sandbox: the license and the email address.</span> The sandbox uses made-up ones, so it never asks DC about a license. The address, the independence answers and duplicates are checked.</p>
        @endif
        @if ($checks === [])
            <p class="mt-2 text-muted">Not run yet. They run with the eligibility check below.</p>
        @else
            <x-rtable label="Automatic checks table">
                <table data-rtable="stack" class="w-full text-left" data-application-checks>
                    <caption class="sr-only">Each automatic check, its result and when it ran</caption>
                    <thead class="border-b border-line/70 text-sm text-muted">
                        <tr>
                            <th scope="col" class="px-5 py-3 font-semibold sm:px-6">Check</th>
                            <th scope="col" class="px-5 py-3 font-semibold">Result</th>
                            <th scope="col" class="px-5 py-3 font-semibold">What we found</th>
                            <th scope="col" class="px-5 py-3 font-semibold">When (DC time)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        @foreach ($checks as $name => $line)
                            <tr data-check="{{ $name }}" data-result="{{ $line->result }}">
                                <th scope="row" data-primary class="px-5 py-3 text-left font-semibold sm:px-6">{{ $line->label() }}</th>
                                <td data-label="Result" class="px-5 py-3 whitespace-nowrap font-semibold {{ $line->passed() ? 'text-ok' : 'text-hold' }}"><span aria-hidden="true">{{ $line->passed() ? '✓' : ($line->result === 'failed' ? '✕' : '–') }}</span> {{ $line->resultLabel() }}</td>
                                <td data-label="What we found" class="px-5 py-3">{{ $line->sentence() }}</td>
                                <td data-label="When (DC time)" class="px-5 py-3 whitespace-nowrap tabular">{{ $line->checked_at?->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A') ?? 'Not yet' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-rtable>
            <p class="mt-3 max-w-[60rem] text-sm text-muted">These checks only report. The names on DC's license record are compared and never saved or shown, and none of this goes to the AI.</p>
        @endif
        @if ($duplicates !== [])
            <h3 class="mt-5 font-bold text-ink">Who else has the same details</h3>
            <ul class="mt-2 list-disc space-y-1 pl-5" data-duplicates>
                @foreach ($duplicates as $match)
                    @php
                        $other = $match['application'] ?? $match['merchant'];
                        $same = collect($match['kinds'])->map(fn ($k) => Duplicates::KINDS[$k])->join(', ', ' and ');
                    @endphp
                    <li>Same {{ $same }}:
                        @if ($other === null) a Local Goods login that isn't a shop's. The shop needs another email to sign in with.
                        @elseif ($other->district_id !== $a->district_id) {{ $match['application'] ? 'an application' : 'a shop' }} in another district.
                        @elseif ($match['application']) <a href="{{ route('bid-admin.applications.show', $other) }}" class="{{ $link }}">{{ $other->business_name }}, application #{{ $other->id }}</a> ({{ lcfirst($other->statusLabel()) }}).
                        @else {{ $other->name }}, {{ $other->address }}.
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($decide && $a->licence_number !== null && ! \App\Services\Sandbox\Sandbox::active())
            <p class="mt-3"><a href="{{ DcLicences::recordUrl($a->licence_number) }}" target="_blank" rel="noopener noreferrer" class="tap-target {{ $link }}">See DC's record for this license (opens in a new tab)</a></p>
        @endif
        @if ($a->status === MerchantApplication::ELIGIBILITY_CHECKED)
            <form method="POST" action="{{ route('bid-admin.applications.recheck', $a) }}" data-busy="Checking again…" class="mt-4">
                @csrf
                <x-button type="submit" variant="secondary" :disabled="! $decide">Run these checks again</x-button>
                <p class="mt-1 text-sm text-muted">For example, when DC didn't answer. The AI is not asked again.</p>
            </form>
        @endif
    </section>

    <section aria-labelledby="ai-heading" class="rule-heavy">
        <h2 id="ai-heading" class="stop-subtitle">Merchant Eligibility Matching: a suggestion</h2>
        @if ($a->ai_classification === null)
            <p class="mt-2 text-muted">Not asked yet.</p>
        @else
            <dl class="mt-4 grid max-w-[60rem] gap-x-6 gap-y-2 border-t border-ink pt-3 sm:grid-cols-[max-content_1fr]">
                <dt class="text-muted">Suggestion</dt><dd class="font-semibold">{{ str_replace('_', ' ', ucfirst($a->ai_classification)) }}{{ $a->ai_eligible ? ' (looks eligible)' : ' (does not look eligible)' }}</dd>
                <dt class="text-muted">Confidence</dt><dd class="tabular">{{ round(100 * $a->ai_confidence) }}% ({{ $confidenceWords($a->ai_confidence) }}){{ $a->ai_needs_review ? ' · flagged for a closer look' : '' }}</dd>
                <dt class="text-muted">Reasoning</dt><dd class="max-w-prose">{{ $a->ai_reasoning }}</dd>
                <dt class="text-muted">Source</dt><dd class="tabular">{{ $a->ai_model === \Database\Seeders\DatabaseSeeder::SEEDED_SUGGESTION ? 'Seeded example, not an AI answer' : 'Prompt '.$a->ai_prompt_version.' · '.$a->ai_model }}</dd>
            </dl>
            <p class="mt-4 max-w-[60rem] border-t-[3px] border-primary bg-primary-tint px-4 py-3 text-sm">
                <span class="font-semibold">Suggestion only: a BID admin decides.</span> The AI saw only the name, address and category the shop gave
                (no license activity, no email, not the shop's own answer). It judged from its own training knowledge and did not search the web,
                so it may not know about recent sales, closures or new owners.
            </p>
        @endif
    </section>

    <section aria-labelledby="decide-heading" class="decision-panel p-5 sm:p-6">
        <h2 id="decide-heading" class="stop-subtitle">Decide</h2>
        <fieldset class="contents" @disabled(! $decide)>
            <div class="mt-4 space-y-6">
                @if ($canCheck)
                    <form method="POST" action="{{ route('bid-admin.applications.check', $a) }}" data-busy="Checking the address and asking the AI…">
                        @csrf
                        <x-button type="submit" variant="secondary" :disabled="! $decide">{{ $a->status === MerchantApplication::APPLIED ? 'Run the eligibility check' : 'Run the check again' }}</x-button>
                        <p class="mt-1 text-sm text-muted">Looks up the address and the license in DC's records, looks for duplicates, and asks the AI once.</p>
                    </form>
                @endif
                @if ($canCheck)
                    <form method="POST" action="{{ route('bid-admin.applications.correction', $a) }}" data-busy="Asking the shop…" class="max-w-2xl space-y-3">
                        @csrf
                        <x-error-summary bag="correction" :fields="['note' => ['What to correct', 'correction-note']]" />
                        @if ($a->correction_note)
                            <p class="ledger-note text-sm" data-correction-asked><span class="font-semibold">Waiting for the shop to correct:</span> {{ $a->correction_note }}</p>
                        @endif
                        <x-field name="note" id="correction-note" label="Ask the shop to correct something" hint="The shop sees this. When it corrects an answer, the checks start over." :error="$errors->correction->first('note') ?: null">
                            <textarea id="correction-note" name="note" rows="2" required minlength="5" maxlength="1000" class="{{ $input }}"></textarea>
                        </x-field>
                        <x-button type="submit" variant="secondary" :disabled="! $decide">Ask for a correction</x-button>
                    </form>
                @endif
                @if ($canDecline)
                    @php
                        $declineThis = \App\Support\Confirmations::declineApplication($a);
                        $declineRoute = route('bid-admin.applications.decline', $a);
                        $open = $canApprove ? array_filter($checks, fn ($line) => $line->needsExplanation()) : [];
                        $bag = $errors->decide;
                        $fields = ['reason' => ['Reason', 'decide-reason']];
                        foreach (array_keys(ReviewChecklist::TICKS) as $tick) { $fields['ticks.'.$tick] = ['Checklist', 'tick-'.$tick]; }
                        foreach ($open as $name => $line) { $fields['explanations.'.$name] = [$line->label(), 'explain-'.$name]; }
                    @endphp
                    <form method="POST" data-busy="Saving your decision…" action="{{ $canApprove ? route('bid-admin.applications.approve', $a) : $declineRoute }}" id="{{ $declineThis->formId() }}" class="max-w-2xl space-y-5 border-t border-line pt-6">
                        @csrf
                        <x-error-summary bag="decide" :fields="$fields" :others="true" />
                        <input type="hidden" name="seen" value="{{ $seen }}">
                        <fieldset data-review-checklist>
                            <legend class="font-bold text-ink">Before you approve or decline, tick what you looked at</legend>
                            <div class="mt-1">
                                @foreach (ReviewChecklist::TICKS as $tick => $words)
                                    <label class="flex min-h-11 items-center gap-3 py-1">
                                        <input type="checkbox" id="tick-{{ $tick }}" name="ticks[{{ $tick }}]" value="1" required class="size-5 shrink-0 accent-primary" @checked(old('ticks.'.$tick))
                                               @if ($bag->has('ticks.'.$tick)) aria-invalid="true" aria-describedby="ticks-error" @endif>
                                        {{ $words }}
                                    </label>
                                @endforeach
                            </div>
                            @if ($bag->has('ticks.*'))<p id="ticks-error" class="mt-1 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span> {{ ReviewChecklist::TICK_ALL }}</p>@endif
                        </fieldset>
                        @if ($open !== [])
                            <fieldset class="space-y-4" data-open-lines>
                                <legend class="font-bold text-ink">Open lines: to approve, say why you accept each one</legend>
                                @foreach ($open as $name => $line)
                                    <x-field name="explanations[{{ $name }}]" id="explain-{{ $name }}" :label="$line->label().': '.lcfirst($line->resultLabel())" :hint="$line->sentence()" :error="$bag->first('explanations.'.$name) ?: null">
                                        <textarea id="explain-{{ $name }}" name="explanations[{{ $name }}]" rows="2" maxlength="500" class="{{ $input }}">{{ old('explanations.'.$name) }}</textarea>
                                    </x-field>
                                @endforeach
                                <p class="text-sm text-muted">Only staff who decide applications see these.</p>
                            </fieldset>
                        @endif
                        <x-field name="reason" id="decide-reason" label="Reason to approve or decline" hint="The shop sees this." :error="$bag->first('reason') ?: null">
                            <textarea id="decide-reason" name="reason" rows="2" required minlength="5" maxlength="1000" class="{{ $input }}">{{ old('reason') }}</textarea>
                        </x-field>
                        @if ($cannot)<p class="font-semibold text-hold" data-cannot-approve>{{ $cannot }}</p>@endif
                        <div class="flex flex-wrap gap-3">
                            @if ($a->status === MerchantApplication::ELIGIBILITY_CHECKED)
                                <x-button type="submit" :disabled="! $decide || ! $canApprove">Approve for the district</x-button>
                            @endif
                            <x-button type="submit" variant="secondary" :disabled="! $decide" formaction="{{ $declineRoute }}" data-confirm="{{ $declineThis->dialogId() }}">Decline</x-button>
                        </div>
                    </form>
                    <x-confirm :confirmation="$declineThis" :formaction="$declineRoute" />
                @endif
                @if (! $canCheck && ! $canDecline)
                    <p class="text-muted">
                        @switch($a->status)
                            @case(MerchantApplication::DECLINED) Declined: {{ $a->decline_reason }} @break
                            @case(MerchantApplication::BID_APPROVED) Approved. Waiting for the shop to sign in from its status link and set up Stripe payouts. @break
                            @case(MerchantApplication::STRIPE_ONBOARDING) {{ $a->waitsForLocalGoods() ? 'Stripe can pay the shop. It goes live once Local Goods has checked it.' : 'The shop is setting up Stripe payouts. Then Local Goods checks it, and it goes live.' }} @break
                            @default Live: employees can spend credits at {{ $a->merchant?->name ?? 'this shop' }}.
                                @if (\App\Services\Sandbox\Sandbox::active()) {{ MerchantApplications::SANDBOX_STEPS_SIMULATED }} @endif
                        @endswitch
                    </p>
                @endif
            </div>
        </fieldset>
    </section>

    <section aria-labelledby="history-heading" class="rule-heavy space-y-3">
        <h2 id="history-heading" class="stop-subtitle">Every step</h2>
        <x-rtable label="Application steps table">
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
                            <td data-label="Step" class="px-5 py-3">{{ $event->title() }}</td>
                            <td data-label="Who" class="px-5 py-3">{{ $event->actorLabel() === 'You (the applicant)' ? 'Applicant' : $event->actorLabel() }}</td>
                            <td data-label="Why" class="px-5 py-3">
                                {{ $event->reason }}
                                @if ($event->checklist)
                                    <details class="mt-1 text-sm" data-saved-checklist>
                                        <summary class="tap-target cursor-pointer font-semibold text-primary">The checklist</summary>
                                        <ul class="mt-1 list-disc space-y-1 pl-5">
                                            @foreach ($event->checklist['ticks'] as $tick)<li>{{ ReviewChecklist::TICKS[$tick] ?? $tick }}</li>@endforeach
                                            @foreach ($event->checklist['explanations'] as $name => $why)<li>{{ ApplicationChecks::LINES[$name] ?? $name }}, accepted because: {{ $seesEmail ? $why : $hidden }}</li>@endforeach
                                        </ul>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-rtable>
    </section>
</div>
</x-app-shell>
