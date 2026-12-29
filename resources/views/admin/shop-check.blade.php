@php
    use App\Services\Districts\ApplicantAnswers;
    use App\Services\Districts\Checks\ApplicationChecks;
    use App\Services\Districts\Checks\DcLicences;
    use App\Support\Confirmations;

    $input = 'block w-full rounded-lg border-2 border-edge bg-surface px-3 py-2 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $when = fn ($time) => $time->setTimezone(config('fraud.timezone'))->format('M j, Y g:i A').' (DC time)';
    $waiting = $merchant->confirmation_needed_at !== null;
    $new = $merchant->isSettingUp();
    $confirmThis = Confirmations::confirmShop($merchant);
@endphp
<x-app-shell :title="$merchant->name.' · Shop Checks'" active="shop-checks">
<div class="admin-desk space-y-12">
    <header>
        <p class="mb-4"><a href="{{ route('admin.shop-checks') }}" class="tap-target {{ $link }}"><span aria-hidden="true">←</span> All shop checks</a></p>
        <x-station-sign as="p">Shop check</x-station-sign>
        <h1 class="page-title">{{ $merchant->name }}</h1>
        <p class="mt-4"><x-badge :wrap="true">{{ $waiting ? 'Waiting for you' : ($merchant->isApprovedAndLive() ? 'Confirmed and live' : 'Not waiting') }}</x-badge></p>
    </header>

    <section aria-labelledby="facts-heading" class="rule-heavy">
        <h2 id="facts-heading" class="stop-subtitle">What the shop told us</h2>
        <dl class="mt-4 grid max-w-[60rem] gap-x-6 gap-y-3 border-t border-ink pt-3 sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted">Legal name</dt><dd class="text-lg font-bold" data-legal-name>{{ $merchant->legal_name ?? 'Not given: this shop applied before we asked' }}</dd>
            <dt class="text-muted">Trading name</dt><dd class="font-semibold">{{ $merchant->name }}</dd>
            <dt class="text-muted">Address</dt><dd>{{ $merchant->address }}</dd>
            <dt class="text-muted">License number</dt><dd class="tabular">{{ $merchant->licence_number ?? 'Not given' }}
                @if ($merchant->licence_number)<br><a href="{{ DcLicences::recordUrl($merchant->licence_number) }}" target="_blank" rel="noopener noreferrer" class="tap-target {{ $link }}">See DC's record for this license (opens in a new tab)</a>@endif</dd>
            @foreach ($licence as $line)
                <dt class="text-muted">{{ $line->label() }}</dt><dd data-licence-result><span class="font-semibold {{ $line->passed() ? 'text-ok' : 'text-hold' }}">{{ $line->resultLabel() }}.</span> {{ $line->sentence() }} @if ($line->checked_at)<span class="text-sm text-muted">Checked {{ $when($line->checked_at) }}.</span>@endif</dd>
            @endforeach
            @if ($application === null)
                <dt class="text-muted">Application</dt><dd>Deleted, as our Privacy page promises. The license result went with it, so open DC's record or ask the shop.</dd>
            @else
                <dt class="text-muted">Signed by</dt><dd>@if ($statement){{ $statement->name }}, {{ lcfirst(ApplicantAnswers::ROLES[$statement->role]) }}, {{ $when($statement->signed_at) }}@else Not signed @endif</dd>
                <dt class="text-muted">Phone on the form</dt><dd class="tabular">{{ $application->phoneLabel() ?? 'Not given' }}</dd>
                @if ($approval)
                    <dt class="text-muted">Approved by</dt><dd>{{ $approval->actorLabel() }}, {{ $when($approval->created_at) }}: {{ $approval->reason }}
                        @foreach ($approval->checklist['explanations'] ?? [] as $name => $why)<br>{{ ApplicationChecks::LINES[$name] ?? $name }}, accepted because: {{ $why }}@endforeach</dd>
                @endif
                <dt class="text-muted">All answers</dt><dd><a href="{{ route('bid-admin.applications.show', $application) }}" class="{{ $link }}">Open the application</a></dd>
            @endif
        </dl>
    </section>

    <section aria-labelledby="compare-heading" class="rule-heavy" data-what-to-compare>
        <h2 id="compare-heading" class="stop-subtitle">What to compare</h2>
        <ol class="mt-4 max-w-[60rem] list-decimal space-y-3 pl-5">
            <li>In the Stripe Dashboard, in test mode, open <strong>Connect</strong>, then <strong>Connected accounts</strong>. Search for <span class="font-mono wrap-anywhere-safe">{{ $merchant->stripe_account_id ?? 'the account (none yet)' }}</span> and click it.</li>
            <li>Look for the <strong>legal business name</strong>, under <strong>Profile</strong> or <strong>Personal details</strong>. It should be the same business as the legal name above. Small differences like "LLC" are fine.</li>
            <li>The <strong>display name</strong> and <strong>contact email</strong> there prove nothing: Local Goods filled them in.</li>
            <li>Check that nothing is listed under <strong>Actions required</strong>, and that transfers are active under <strong>Capabilities</strong>.</li>
            <li><strong>If the legal name isn't there</strong> (Stripe's help pages don't say whether we can see it for this kind of account): call the shop on a number you find yourself, on its website or its door, not the number on the form. Ask the owner to open their Stripe page and read out the legal business name.</li>
            <li>Check that the shop is open at this address.</li>
        </ol>
    </section>

    @if ($waiting)
        <section aria-labelledby="decide-heading" class="decision-panel space-y-8 p-5 sm:p-6">
            <h2 id="decide-heading" class="stop-subtitle">Decide</h2>
            <form method="POST" action="{{ route('admin.shop-checks.confirm', $merchant) }}" data-busy="Confirming…" id="{{ $confirmThis->formId() }}" class="max-w-2xl space-y-4">
                @csrf
                <x-error-summary bag="confirm" :fields="['compared' => ['Compared', 'compared'], 'reason' => ['How you checked it', 'confirm-reason']]" :others="true" />
                <input type="hidden" name="shown" value="{{ $shown }}">
                <div>
                    <label class="flex min-h-11 items-center gap-3"><input type="checkbox" id="compared" name="compared" value="1" required class="size-5 shrink-0 accent-primary" @checked(old('compared')) @if ($errors->confirm->has('compared')) aria-invalid="true" aria-describedby="compared-error" @endif>
                        I compared the legal name with Stripe, or heard it from the shop on a number I found myself.</label>
                    @if ($errors->confirm->has('compared'))<p id="compared-error" class="mt-1 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span> {{ $errors->confirm->first('compared') }}</p>@endif
                </div>
                <x-field name="reason" id="confirm-reason" label="How you checked it" hint="Kept with the shop. The shop doesn't see this." :error="$errors->confirm->first('reason') ?: null">
                    <textarea id="confirm-reason" name="reason" rows="2" required minlength="5" maxlength="1000" class="{{ $input }}">{{ $errors->confirm->any() ? old('reason') : '' }}</textarea>
                </x-field>
                <x-button type="submit" data-confirm="{{ $confirmThis->dialogId() }}">{{ $confirmThis->confirmLabel }}</x-button>
                <p class="text-sm text-muted">{{ $new ? 'The shop goes live at once.' : 'Its payouts start again at once, and what it is owed is sent.' }} We ask for your password.</p>
            </form>
            <x-confirm :confirmation="$confirmThis" />

            <form method="POST" action="{{ route('admin.shop-checks.tell', $merchant) }}" data-busy="Saving your note…" class="max-w-2xl space-y-4 border-t border-line pt-6">
                @csrf
                <x-error-summary bag="tell" :fields="['note' => ['What is missing', 'tell-note']]" />
                @if ($note)<p class="ledger-note text-sm" data-told><span class="font-semibold">The shop was told:</span> {{ $note }}</p>@endif
                <x-field name="note" id="tell-note" label="Something doesn't fit: tell the shop what is missing" hint="The shop sees this. {{ $new ? 'It stays not live.' : 'Its payouts keep waiting.' }}" :error="$errors->tell->first('note') ?: null">
                    <textarea id="tell-note" name="note" rows="2" required minlength="5" maxlength="1000" class="{{ $input }}">{{ $errors->tell->any() ? old('note') : '' }}</textarea>
                </x-field>
                <x-button type="submit" variant="secondary">Tell the shop</x-button>
            </form>
        </section>
    @endif

    <section aria-labelledby="history-heading" class="rule-heavy">
        <h2 id="history-heading" class="stop-subtitle">Every step</h2>
        <ol class="mt-4 space-y-3">
            @foreach ($history as $change)
                <li data-status-change><span class="font-semibold">{{ $change->label() }}</span>, {{ $when($change->created_at) }}, {{ $change->who() }}: {{ $change->reason }}</li>
            @endforeach
        </ol>
    </section>
</div>
</x-app-shell>
