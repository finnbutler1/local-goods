@php
    use Illuminate\Support\Carbon;

    $link = 'tap-target font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    // The status word in each column: large, bold, in the status's own color, always with its words.
    $status = fn (?bool $good) => 'money text-4xl '.match ($good) { true => 'text-ok', false => 'text-danger', default => 'text-ink' };
    $dc = fn ($at) => Carbon::parse($at)->setTimezone('America/New_York');
    $state = $activity['state'];
    $today = $activity['today'];
    // The stored check is an array, and the demo activity page needs all of it. Here only its result matters.
    $reconciled = $today['reconciliation'] === null ? null : (bool) ($today['reconciliation']['matches'] ?? false);
    $reconciledFully = (bool) ($today['reconciliation']['complete'] ?? true);
    $name = Str::before(auth()->user()->name, ' ');
@endphp

<x-app-shell title="Home" active="home" :context="$platform ? 'Local Goods platform' : null">
<div class="admin-desk space-y-12">
    <header>
        <x-station-sign as="p">{{ $platform ? 'Platform Admin' : 'BID Admin' }}</x-station-sign>
        <h1 class="page-title">Home</h1>
        <p class="mt-3 text-2xl font-bold tracking-tight text-ink">Welcome back, {{ $name }}.</p>
        <p class="page-lede">
            What needs a person, how the money checks are doing, and what happened lately. Every card links to its page;
            the menu has the rest. Nothing here is decided automatically.
        </p>
    </header>

    @if ($blocked)
        <section role="alert" aria-labelledby="payments-blocked-heading" class="border-t-[3px] border-hold bg-hold-bg px-4 py-4 text-hold sm:px-5" data-payments-blocked>
            <h2 id="payments-blocked-heading" class="text-lg font-bold tracking-tight">Payments are blocked</h2>
            <p class="mt-1">No one can buy credits, and no merchant is paid. Sign-in, giving credits and spending still work, and every sale stays owed.</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">
                @foreach ($blocked as $problem)
                    <li class="wrap-anywhere-safe">{{ $problem }}</li>
                @endforeach
            </ul>
            <p class="mt-2">Set the three Stripe test keys in the Beanstalk console to switch payments back on.</p>
        </section>
    @endif
    @if ($databaseOff)
        <section role="alert" aria-labelledby="database-off-heading" class="border-t-[3px] border-hold bg-hold-bg px-4 py-4 text-hold sm:px-5" data-database-not-encrypted>
            <h2 id="database-off-heading" class="text-lg font-bold tracking-tight">The database connection is not encrypted</h2>
            <p class="mt-1">The site works as usual, but what it and its database send each other could be read inside our network.</p>
            <p class="mt-2">In the Beanstalk console, remove DB_TLS. It is set to "false" only for an emergency. This goes away once the connection is encrypted again.</p>
        </section>
    @endif
    @if ($waitingSales?->sales > 0)
        <p class="border-t-[3px] border-hold bg-hold-bg px-4 py-4 text-hold sm:px-5" data-unfunded-sales="{{ $waitingSales->sales }}">
            {{ $waitingSales->sales }} {{ Str::plural('sale', (int) $waitingSales->sales) }} ({{ \App\Support\Money::format((int) $waitingSales->cents) }}) from when payments were blocked {{ $waitingSales->sales == 1 ? 'is' : 'are' }} still owed to merchants.
            They are paid, oldest first, once that employer buys credits through Stripe.
        </p>
    @endif

    @if ($moneyCheckOverdue)
        <section role="alert" aria-labelledby="money-check-overdue-heading" class="border-t-[3px] border-hold bg-hold-bg px-4 py-4 text-hold sm:px-5" data-money-check-overdue>
            <h2 id="money-check-overdue-heading" class="text-lg font-bold tracking-tight">No daily money check has finished in the last 24 hours</h2>
            <p class="mt-1">{{ $moneyCheck ? 'The last one finished '.$dc($moneyCheck->finished_at)->format('M j, Y, g:i A').'.' : 'None has finished yet.' }}
                Until one does, nobody has compared the ledger with Stripe. It is tried again every hour.</p>
            @if ($moneyCheckLast?->status === \App\Models\MoneyCheck::STATUS_ERROR)
                <p class="wrap-anywhere-safe mt-1">The last try stopped: {{ $moneyCheckLast->error }}</p>
            @endif
            <p class="mt-2"><a href="{{ route('admin.reconciliation') }}" class="tap-target font-semibold underline underline-offset-4">Check by hand on Reconciliation</a></p>
        </section>
    @endif

    @include('partials.waiting-for-a-person')

    <div @class(['grid gap-x-8 gap-y-10 sm:grid-cols-2', 'xl:grid-cols-3' => $platform])>
        <section aria-labelledby="home-solvency-heading" class="rule-top card-link flex flex-col" data-home-card="solvency">
            <h2 id="home-solvency-heading" class="figure-label">Solvency Check</h2>
            @if ($run)
                <p class="mt-2"><span class="{{ $status($run->passed) }}">{{ $run->passed ? 'Pass' : 'Fail' }}</span></p>
                <p class="mt-2 text-sm text-muted">
                    Last run <span class="tabular">{{ $dc($run->created_at)->format('M j, Y, g:i A') }}</span>, {{ $run->created_at->diffForHumans() }}, by {{ $run->triggerLabel() }}.
                </p>
                <p class="mt-2 text-sm">
                    {{ $run->passed
                        ? 'The money held has covered every promise at every moment checked.'
                        : 'At some moment the money held did not cover every promise. The money page names the window.' }}
                </p>
            @else
                <p class="mt-2 text-sm text-muted">No check has been recorded yet.</p>
            @endif
            <p class="mt-auto pt-3"><a href="{{ route('money') }}" class="stretched-link {{ $link }}">Where the Money Is <span aria-hidden="true">→</span></a></p>
        </section>

        @if ($platform)
            @php $dailyGood = $moneyCheck === null ? null : ($moneyCheck->status !== \App\Models\MoneyCheck::STATUS_PASSED ? false : ($moneyCheck->fully_checked ? true : null)); @endphp
            <section aria-labelledby="home-money-check-heading" class="rule-top card-link flex flex-col" data-home-card="money-check">
                <h2 id="home-money-check-heading" class="figure-label">Daily Check</h2>
                <p class="mt-2"><span class="{{ $status($dailyGood) }}">{{ $moneyCheck === null ? 'Not run yet' : match ($dailyGood) { true => 'Pass', false => 'Problem', default => 'Not fully checked' } }}</span></p>
                @if ($moneyCheck)
                    <p class="mt-2 text-sm text-muted">Finished <span class="tabular">{{ $dc($moneyCheck->finished_at)->format('M j, Y, g:i A') }}</span>.</p>
                    <p class="mt-2 text-sm">
                        @if ($dailyGood === false)
                            @if ($moneyCheck->solvencyCheck && ! $moneyCheck->solvencyCheck->passed) The solvency check failed. @endif
                            {{ $moneyCheck->mismatch_count }} {{ Str::plural('difference', $moneyCheck->mismatch_count) }} with Stripe.
                            @if ($moneyCheck->open_shortfall_cents > 0) {{ \App\Support\Money::format($moneyCheck->open_shortfall_cents) }} is still missing after refunds or disputes. @endif
                            @unless ($moneyCheck->fully_checked) Not everything could be read. @endunless
                        @elseif ($dailyGood)
                            The ledger and Stripe agreed, and the money held covered every promise.
                        @else
                            No problem was found, but not everything in Stripe could be read.
                        @endif
                    </p>
                @else
                    <p class="mt-2 text-sm text-muted">It runs by itself once a day and compares the whole ledger with Stripe.</p>
                @endif
                <p class="mt-auto pt-3"><a href="{{ route('admin.reconciliation') }}" class="stretched-link {{ $link }}">See the details <span aria-hidden="true">→</span></a></p>
            </section>
            <section aria-labelledby="home-reconciliation-heading" class="rule-top card-link flex flex-col" data-home-card="reconciliation">
                <h2 id="home-reconciliation-heading" class="figure-label">Reconciliation</h2>
                @if ($reconciled === null)
                    <p class="mt-2"><span class="{{ $status(null) }}">Not checked today</span></p>
                    <p class="mt-2 text-sm text-muted">The page reads Stripe only when you open it.</p>
                @else
                    <p class="mt-2"><span class="{{ $status($reconciledFully ? $reconciled : null) }}">{{ ! $reconciledFully ? 'Not fully checked' : ($reconciled ? 'Matches' : 'Mismatch') }}</span></p>
                    <p class="mt-2 text-sm text-muted">The latest check by the demo activity generator today.</p>
                @endif
                <p class="mt-auto pt-3"><a href="{{ route('admin.reconciliation') }}" class="stretched-link {{ $link }}">Reconciliation <span aria-hidden="true">→</span></a></p>
            </section>
        @endif

        @if ($showsDemoActivity)
        <section aria-labelledby="home-activity-heading" class="rule-top card-link flex flex-col" data-home-card="demo-activity">
            <h2 id="home-activity-heading" class="figure-label">Demo Activity</h2>
            <p class="mt-2"><span class="{{ $status($state === 'on' ? true : null) }}">{{ match ($state) { 'on' => 'On', 'ended' => 'Ended', default => 'Off' } }}</span></p>
            @if ($state === 'on')
                <p class="mt-2 text-sm text-muted">
                    Today: {{ $today['done'] }} of {{ $today['planned'] }} done@if ($today['failed'] > 0), {{ $today['failed'] }} failed@endif.
                    @if ($today['halted']) The day was stopped.@endif
                </p>
            @else
                <p class="mt-2 text-sm text-muted">The scheduled generator is not running.</p>
            @endif
            <p class="mt-auto pt-3"><a href="{{ route('bid-admin.demo-activity') }}" class="stretched-link {{ $link }}">Demo Activity <span aria-hidden="true">→</span></a></p>
        </section>
        @endif

        @if ($platform)
            <section aria-labelledby="home-feedback-heading" class="rule-top card-link flex flex-col" data-home-card="feedback">
                <h2 id="home-feedback-heading" class="figure-label">Feedback</h2>
                <p class="mt-2"><span class="{{ $status(null) }}">{{ $unreadFeedback }}</span></p>
                <p class="mt-2 text-sm text-muted">{{ $unreadFeedback === 0 ? 'No new feedback.' : $unreadFeedback.' new '.Str::plural('item', $unreadFeedback).' from reviewers.' }}</p>
                <p class="mt-auto pt-3"><a href="{{ route('admin.feedback.index') }}" class="stretched-link {{ $link }}">Feedback <span aria-hidden="true">→</span></a></p>
            </section>
            <section aria-labelledby="home-contact-heading" class="rule-top card-link flex flex-col" data-home-card="contact">
                <h2 id="home-contact-heading" class="figure-label">Contact messages</h2>
                <p class="mt-2"><span class="{{ $status(null) }}" data-unread-contact>{{ $unreadContact }}</span></p>
                <p class="mt-2 text-sm text-muted">{{ $unreadContact === 0 ? 'No unread messages.' : $unreadContact.' unread '.Str::plural('message', $unreadContact).' from the Contact page.' }}</p>
                <p class="mt-auto pt-3"><a href="{{ route('admin.contact.index') }}" class="stretched-link {{ $link }}">Contact messages <span aria-hidden="true">→</span></a></p>
            </section>
        @endif
    </div>

    @if ($platform)
        <section aria-labelledby="home-public-link-heading" class="rule-top" data-home-card="public-judge-link">
            <h2 id="home-public-link-heading" class="figure-label">Public judge link</h2>
            @if ($publicJudgeUrl)
                <div class="print-hide mt-3 flex flex-col gap-2 sm:flex-row">
                    <label for="public-judge-link" class="sr-only">Public judge link</label>
                    <input id="public-judge-link" type="text" readonly value="{{ $publicJudgeUrl }}"
                           class="block w-full rounded-xl border-2 border-muted bg-surface px-3 py-3 font-mono focus-visible:border-primary" data-select-on-focus>
                    <x-copy-button target="public-judge-link" what="public judge link" class="copy-wrap-field" />
                </div>
                <p class="mt-2 text-sm text-muted">Read-only access for judges and guests. Anyone with this link can look around but can't change anything.</p>
            @else
                <p class="mt-2 text-sm text-muted">Not set: add PUBLIC_JUDGE_URL in the Beanstalk environment properties.</p>
            @endif
        </section>
    @endif

    @if ($platform && $email)
        <section aria-labelledby="home-email-heading" class="rule-top" data-home-card="email">
            <h2 id="home-email-heading" class="figure-label">Email</h2>
            <p class="mt-2"><span data-email-status>{{ $email['status'] }}</span></p>
            @if ($email['on'])
                <p class="mt-2 text-sm text-muted">Sent through Amazon SES ({{ $email['region'] }}) from {{ $email['from'] }}; replies go to {{ $email['reply_to'] }}.</p>
            @else
                <p class="mt-2 text-sm text-muted">Nothing is emailed: invite links are copied by hand and there is no password reset by email. Set MAIL_MAILER to "ses" in Beanstalk to turn email on.</p>
            @endif
            <p class="mt-2 text-sm text-muted" data-email-counts>Last 7 days: {{ $email['counts'] }}.</p>
            <form method="POST" action="{{ route('admin.email.test') }}" class="print-hide mt-3" data-busy="Sending the test email…">
                @csrf
                <x-button type="submit" :disabled="! $email['on']">Send a test email to me</x-button>
                @unless ($email['on'])
                    <p class="mt-2 text-sm text-muted">Unavailable while email is off.</p>
                @endunless
            </form>
        </section>
    @endif

    <section aria-labelledby="home-recent-heading" data-home-card="recent">
        <x-station-sign heading-id="home-recent-heading">Recent Activity</x-station-sign>
        @if ($recent->isEmpty())
            <x-empty-state class="mt-4">Nothing has been decided or asked for yet.</x-empty-state>
        @else
            <ul id="recent-activity-rows" class="mt-4 border-t border-ink">
                @foreach ($recent as $row)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-b border-line py-2.5" @if ($loop->index >= \App\Support\ShowMore::ACTIVITY) data-more @endif>
                        <a href="{{ $row['url'] }}" class="{{ $link }}">{{ $row['text'] }}</a>
                        <time datetime="{{ $row['at']->toIso8601String() }}" class="tabular text-sm text-muted">{{ $dc($row['at'])->format('M j, g:i A') }}</time>
                    </li>
                @endforeach
            </ul>
            <x-show-more target="recent-activity-rows" :limit="\App\Support\ShowMore::ACTIVITY" :loaded="$recent->count()" noun="activity" />
        @endif
    </section>
</div>
</x-app-shell>
