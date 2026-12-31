@php
    $user = auth()->user();
    $role = $user->actingRole() ?? $user->accountType();   // the role this account acts as (users.role is retired, ADR 0047 step 11)
    $isJudge = $role === \App\Enums\Role::Judge;
    $giver = ($user->employee?->employer?->organizationKind() ?? \App\Enums\OrganizationKind::Employer)->giver();
@endphp

<x-app-shell title="What We Store About You" active="account.data">
<div class="max-w-3xl space-y-8">
    <header>
        <x-station-sign as="p">Your account</x-station-sign>
        <h1 class="page-title">What We Store About You</h1>
        <p class="page-lede text-muted">In plain words, for the account you are signed in with.@if (\App\Support\HonestyLabels::demoFor(auth()->user())) All people and transactions in this demo are fictional.@endif</p>
    </header>

    <x-card as="section" aria-labelledby="data-account-heading">
        <h2 id="data-account-heading" class="text-2xl font-semibold text-primary">Your account</h2>
        <ul class="mt-3 list-disc space-y-1.5 pl-5">
            @if ($isJudge)
                <li>Your name and email address, and that this is a reviewer (judge) account.</li>
            @else
                <li>Your name and email address. What you can do comes from your organizations, below.</li>
            @endif
            @if ($isJudge)
                <li>No password you know. Reviewers sign in with their link, and the account holds a random password nobody knows.</li>
            @else
                <li>A scrambled copy of your password. We never keep the password itself, and nobody here can read it.</li>
                @if ($user->personal_email !== null || $user->sign_in_email_untrusted_at !== null || $user->personal_email_asked_at !== null)
                    <li>About your sign-in email: a personal email if you added one and when you confirmed it, when we stopped sending links to your {{ $giver === 'building' ? 'old' : 'work' }} address, and when you said "Not now" to adding one. Your {{ $giver }} sees none of this.</li>
                @endif
                @if (\App\Models\SignInEmailChange::where('user_id', $user->id)->exists())
                    <li>Requests to add or move your sign-in email: the new address and the dates. Deleted {{ config('retention.sign_in_email_change_days') }} days after they end.</li>
                @endif
                @if ($user->employee?->leavingChanges()->exists())
                    <li>When your {{ $giver }} marked you as having {{ $giver === 'building' ? 'moved out' : 'left' }}, or back, and which {{ $giver === 'building' ? 'building manager' : 'HR admin' }} did.</li>
                @endif
                @if ($user->two_factor_secret !== null)
                    <li>For two-step sign-in: the key your authenticator app uses and your recovery codes, both stored encrypted, and when you turned it on.</li>
                @endif
            @endif
            <li>Lines in the Admin Audit Log, which only Local Goods can open: when, your account number and role, and what was done.
                @if ($user->isStaff())
                    It lists the decisions and changes you make as staff, your sign-ins and sign-outs, two-step changes and spreadsheet downloads.
                @else
                    For your account it lists only two-step changes, invites you used, held payments your shop cancelled and spreadsheet downloads, if any.
                @endif
                Never a password, code, name or email. Sign-ins and downloads are deleted after {{ config('retention.audit_sign_in_months') }} months; the rest is kept {{ config('retention.financial_record_years') }} years.</li>
            <li>When you last visited, and the visit before that, so pages can say what is new since you were here. The app does not record which pages you open.</li>
            @if ($isJudge)
                <li>When you first opened your link.</li>
            @endif
        </ul>
    </x-card>

    @php
        $memberships = $user->memberships()->active()->orderBy('id')->get();
    @endphp
    <x-card as="section" aria-labelledby="data-organizations-heading" data-memberships>
        <h2 id="data-organizations-heading" class="text-2xl font-semibold text-primary">Your organizations</h2>
        @if ($memberships->isEmpty())
            <p class="mt-3">{{ $isJudge ? "None: reviewer accounts aren't linked to an organization." : "None yet: your sign-in isn't linked to an organization." }}</p>
        @else
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                @foreach ($memberships as $membership)
                    @php
                        $via = $membership->invitation_id ? \App\Models\Invitation::with('invitedBy')->find($membership->invitation_id) : null;
                    @endphp
                    <li data-how-you-joined>{{ $membership->organizationName() }}, as {{ $membership->roleLabel() }}, since {{ $membership->created_at?->timezone('America/New_York')->format('F j, Y') }}.
                        @if ($via)
                            You joined with an invite{{ $via->invitedBy ? ' from '.\App\Models\User::initialsOf($via->invitedBy->name) : '' }}, used {{ $via->accepted_at?->timezone('America/New_York')->format('F j, Y') }}.
                        @else
                            Added by Local Goods.
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="mt-3 text-muted">We also keep who added you and when, so there is a record of who gave access to whom.</p>
        @endif
        @php $removed = $user->memberships()->whereNotNull('revoked_at')->orderBy('id')->get(); @endphp
        @if ($removed->isNotEmpty())
            <h3 class="mt-5 font-semibold">Removed access</h3>
            <ul class="mt-2 list-disc space-y-1.5 pl-5" data-removed-memberships>
                @foreach ($removed as $membership)
                    @php $by = $membership->revoked_by_user_id ? \App\Models\User::find($membership->revoked_by_user_id) : null; @endphp
                    <li>
                        {{ $membership->organizationName() }}, as {{ $membership->roleLabel() }}: removed {{ $membership->revoked_at->timezone('America/New_York')->format('F j, Y') }}{{ $by ? ' by '.\App\Models\User::initialsOf($by->name) : '' }}.
                        @if ($membership->revoke_reason) Reason given: “{{ $membership->revoke_reason }}” @endif
                    </li>
                @endforeach
            </ul>
            <p class="mt-3 text-muted">A removed membership and its reason are kept {{ config('retention.financial_record_years') }} years if it touched money, otherwise {{ config('retention.membership_removed_months') }} months, then deleted.</p>
        @endif
        @php
            $restored = \App\Models\Invitation::where('accepted_by_user_id', $user->id)->whereNotNull('previous_revoked_at')->with('previousRevokedBy')->orderBy('id')->get();
        @endphp
        @if ($restored->isNotEmpty())
            <h3 class="mt-5 font-semibold">Access removed, then restored by an invite</h3>
            <ul class="mt-2 list-disc space-y-1.5 pl-5" data-restored-memberships>
                @foreach ($restored as $invite)
                    <li>
                        {{ $invite->organizationName() }}, as {{ $invite->roleLabel() }}: access removed on {{ $invite->previous_revoked_at->timezone('America/New_York')->format('F j, Y') }}{{ $invite->previousRevokedBy ? ' by '.\App\Models\User::initialsOf($invite->previousRevokedBy->name) : '' }}{{ $invite->previous_revoke_reason ? ' (reason given: “'.$invite->previous_revoke_reason.'”)' : '' }}, restored on {{ $invite->accepted_at->timezone('America/New_York')->format('F j, Y') }} by invite.
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    @php
        $sent = \App\Models\Invitation::where('invited_by_user_id', $user->id)->open()->orderBy('expires_at')->get();
    @endphp
    @if ($sent->isNotEmpty())
        <x-card as="section" aria-labelledby="data-invites-heading" data-invites-sent>
            <h2 id="data-invites-heading" class="text-2xl font-semibold text-primary">Invites you sent</h2>
            <p class="mt-3">Pending invite links you made. For each we keep the email you typed, the role, who made it and when, and a fingerprint of the link (never the link itself).</p>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                @foreach ($sent as $invite)
                    <li>{{ $invite->email }}, as {{ $invite->roleLabel() }} at {{ $invite->organizationName() }}, until {{ $invite->expires_at->timezone('America/New_York')->format('F j, Y') }}.</li>
                @endforeach
            </ul>
            <p class="mt-3 text-muted">An invite nobody used is deleted {{ config('retention.invitation_days') }} days after it expires or is revoked.</p>
        </x-card>
    @endif

    @php
        $acceptances = \App\Models\EmployerTermsAcceptance::with('employer')->where('accepted_by_user_id', $user->id)->orderBy('id')->get();
        $applications = \App\Models\EmployerApplication::with('district')->where('contact_email', strtolower($user->email))->orderBy('id')->get();
    @endphp
    @if ($acceptances->isNotEmpty() || $applications->isNotEmpty())
        <x-card as="section" aria-labelledby="data-employer-signup-heading" data-employer-signup-data>
            <h2 id="data-employer-signup-heading" class="text-2xl font-semibold text-primary">Employer sign-up and terms</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                @foreach ($applications as $application)
                    <li>An employer application for {{ $application->organization_name }} in the {{ $application->district->name }}, sent {{ $application->created_at->timezone('America/New_York')->format('F j, Y') }} with your name ({{ $application->contact_name }}), job title ({{ $application->contact_title }}) and this email; now: {{ strtolower($application->statusLabel()) }}.</li>
                @endforeach
                @foreach ($acceptances as $acceptance)
                    <li>You accepted the employer terms (version {{ $acceptance->terms_version }}) for {{ $acceptance->employer?->name }} on {{ $acceptance->accepted_at->timezone('America/New_York')->format('F j, Y') }}, as {{ $acceptance->accepted_by_name }}, {{ $acceptance->accepted_by_title }}.</li>
                @endforeach
            </ul>
            <p class="mt-3 text-muted">How long each is kept is on the <a href="{{ route('privacy') }}#retention-heading" class="font-semibold text-primary underline underline-offset-4">Privacy page</a>.</p>
        </x-card>
    @endif

    @if ($isJudge)
        <x-card as="section" aria-labelledby="data-link-heading">
            <h2 id="data-link-heading" class="text-2xl font-semibold text-primary">Your magic link</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                <li>A scrambled copy (a hash) of your link's secret part. The link itself is not stored, so we cannot show it again.</li>
                <li>The date the account was set up, and the date the link was revoked, if it was.</li>
                <li>Your reviewer type (for example BID, contest judge or personal contact), which decides what you can open and whether your votes are counted in the headline.</li>
                <li>While you are signed in, your browser keeps a fingerprint of the link you used, so a new link ends the old session. Your session lives in a cookie in your browser.</li>
                <li>Your link stops working at the end of judging, or when an admin revokes it.</li>
            </ul>
        </x-card>
        <x-card as="section" aria-labelledby="data-votes-heading">
            <h2 id="data-votes-heading" class="text-2xl font-semibold text-primary">Votes in the independent check</h2>
            <p class="mt-3">Voting in the blind check of the AI has closed. If you voted, we keep each vote (the label you chose and your reason), whether you had seen the evaluation before, which cases were assigned to you and when you submitted.</p>
        </x-card>
    @endif

    @if ($role === \App\Enums\Role::Employee)
        <x-card as="section" aria-labelledby="data-work-heading">
            <h2 id="data-work-heading" class="text-2xl font-semibold text-primary">Your credits and spending</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                <li>Your {{ $giver === 'building' ? 'resident' : 'staff' }} profile: your display name and which {{ $giver }} you belong to.</li>
                <li>Each credit you were given and each payment you made: the amount, the shop, the date and the items you chose.</li>
                <li>Pay codes you asked for, for ten minutes each. The code is stored encrypted, plus a scrambled copy used to look it up.</li>
                <li>Any refund request you sent, and the answer.</li>
                @if ($giver !== 'building')
                    <li>For your employer's payroll: who covers the tax on each gift, any correction HR recorded, and your number in its payroll system, if HR typed one.</li>
                @endif
                <li>Whether you have chosen to stop receiving credits, and each time you stopped or started again (when, and that it was you). No reason is asked for or kept.</li>
            </ul>
            <p class="mt-3">Other people see only your initials and a {{ $giver === 'building' ? '' : 'staff ' }}number, never your full name.</p>
        </x-card>
    @elseif ($role === \App\Enums\Role::Merchant)
        <x-card as="section" aria-labelledby="data-work-heading">
            <h2 id="data-work-heading" class="text-2xl font-semibold text-primary">Your shop</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                <li>Your shop's public business details: trading name, category, address and map point.</li>
                <li>Its legal name and license number, your application with the statement you signed, and any request for a new name or address. Only you, your BID and Local Goods see these.</li>
                <li>Your menu, and your sales, payouts and refunds. Customers show as initials.</li>
                <li>Your Stripe connection status. The bank details you gave Stripe stay with Stripe, not here.</li>
            </ul>
        </x-card>
    @elseif ($role === \App\Enums\Role::EmployerAdmin)
        <x-card as="section" aria-labelledby="data-work-heading">
            <h2 id="data-work-heading" class="text-2xl font-semibold text-primary">Your employer's program</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                <li>Your employer's credit purchases, allowances and budgets.</li>
                <li>Which staff member received which credits. Staff show as initials and a staff number.</li>
                <li>For payroll: who covers the tax on each gift, payroll numbers, any tax rates of your own you typed, and the corrections you record, with your account and the date.</li>
            </ul>
        </x-card>
    @elseif ($role === \App\Enums\Role::BidAdmin || $role === \App\Enums\Role::PlatformAdmin)
        <x-card as="section" aria-labelledby="data-work-heading">
            <h2 id="data-work-heading" class="text-2xl font-semibold text-primary">Decisions you make</h2>
            <p class="mt-3">The decisions you record (approvals, denials, reasons) are kept with your name and role, and other pages show you as initials. They are never edited or deleted, so there is a lasting record of who decided what.</p>
        </x-card>
    @endif

    {{-- Email (ADR 0047 step 10): only while email is on, or once something was sent. --}}
    @php
        $emailSends = \App\Models\EmailSend::where('user_id', $user->id)->orderByDesc('id')->limit(\App\Support\ShowMore::CAP)->get();
        $emailOptOuts = \App\Services\Email\EmailOptOuts::optedOutFor($user->email);
    @endphp
    @if (\App\Support\EmailDelivery::active() || $emailSends->isNotEmpty() || $emailOptOuts !== [])
        <x-card as="section" aria-labelledby="data-email-heading" data-email-data>
            <h2 id="data-email-heading" class="text-2xl font-semibold text-primary">Emails we sent you</h2>
            <ul class="mt-3 list-disc space-y-1.5 pl-5">
                @if ($user->email_verification_required)
                    <li>{{ $user->email_verified_at ? 'You confirmed your email address on '.$user->email_verified_at->setTimezone('America/New_York')->format('F j, Y').'.' : 'You haven\'t confirmed your email address yet.' }}</li>
                @endif
                <li>Optional emails you turned off: {{ $emailOptOuts === [] ? 'none' : collect($emailOptOuts)->map->label()->implode('; ') }}. Change this on <a href="{{ route('account') }}#email-updates" class="font-semibold underline">Your account</a>.</li>
                <li>A send log for {{ config('retention.email_send_days') }} days: which kind of email, when, and whether it went. Never the email's text.</li>
            </ul>
            @if ($emailSends->isNotEmpty())
                <ul class="mt-3 space-y-1 text-sm" data-email-sends>
                    @foreach ($emailSends as $send)
                        <li>{{ $send->created_at->setTimezone('America/New_York')->format('M j, Y, g:i A') }}: {{ $send->type->label() }} ({{ strtolower($send->status->label()) }})</li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    @endif

    <x-card as="section" aria-labelledby="data-session-heading">
        <h2 id="data-session-heading" class="text-2xl font-semibold text-primary">Your visits and your browser</h2>
        <ul class="mt-3 list-disc space-y-1.5 pl-5">
            @if (config('session.driver') === 'database')
                <li>Your sign-in session: a record on our server of which account is signed in, when it signed in, when it was last active and the page's working state{{ config('session.encrypt') ? ' (stored encrypted)' : '' }}. Your browser's cookie holds only its reference number. It holds no IP address or browser string. It stops working after {{ config('session.lifetime') }} minutes without a visit (a staff account: {{ config('staff_session.idle_minutes') }} minutes without activity, and at most {{ config('staff_session.max_hours') }} hours), and at once when you log out. Expired records are deleted every day.</li>
            @else
                <li>Your sign-in session is kept {{ config('session.driver') === 'file' ? 'as a file on our server' : 'in an encrypted cookie in your browser, not on our server' }}. It holds no IP address or browser string.</li>
            @endif
            <li>Rate limits: short-lived counters keyed to your IP address or account, so no one can hammer a form or the sign-in page. Expired ones are deleted every day.</li>
            <li>Cookies: your session cookie (<code>{{ config('session.cookie') }}</code>) and a forgery-protection token (<code>XSRF-TOKEN</code>). If you send an application twice at once, also <code>request_key</code>, for 10 minutes. In a sandbox, also <code>lg_sandbox</code> and <code>lg_sandbox_session</code>.</li>
            <li>Browser storage, on your device only: <code>lg-theme</code> (light, dark or match my device), and for merchants <code>lg-order-sound</code>, <code>lg-sale-alert-cursor</code> and <code>lg-sale-alert-own</code> (the sale pop-up).</li>
        </ul>
        <p class="mt-3">There is no analytics or advertising. The full list, with how long things are kept, is in the <a href="{{ route('privacy') }}" class="font-semibold underline">Privacy Policy</a>.</p>
    </x-card>

    <x-card as="section" aria-labelledby="data-feedback-heading">
        <h2 id="data-feedback-heading" class="text-2xl font-semibold text-primary">Your feedback</h2>
        <p class="mt-3">Each note you send through the Feedback button: the page you were on, your category, rating, severity and comment, and its status.@unless (auth()->user()->isPublicReviewer()) You can <a href="{{ route('account') }}#feedback" class="font-semibold underline">see and edit it here</a>.@endunless</p>
    </x-card>

    <x-card as="section" aria-labelledby="data-not-heading">
        <h2 id="data-not-heading" class="text-2xl font-semibold text-primary">What we do not store</h2>
        <ul class="mt-3 list-disc space-y-1.5 pl-5">
            <li>Card numbers or bank details. Those stay with Stripe.</li>
            <li>Your location, or which pages you browse.</li>
            <li>Anything sent to the AI that names you. The fraud check sees anonymous signals only.</li>
        </ul>
        <p class="mt-3">Money records are append-only by design, so a payment line cannot be erased.</p>
    </x-card>
</div>
</x-app-shell>
