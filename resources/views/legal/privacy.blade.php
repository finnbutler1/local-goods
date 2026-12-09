@extends('layouts.adaptive')

@section('title', 'Privacy Policy · Local Goods')

{{-- Plain-English privacy policy. The "Last updated" date is one config value
     (localgoods.policies_updated) shared with /terms. The cookie and storage
     list below is checked against a list in PrivacyPolicyPageTest: add a new
     cookie or storage key to both. Never name a reviewer or BID contact here.
     Lines marked TODO(retention) have no rule yet; the next change fills them in. --}}
@php
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $email = config('localgoods.contact_email');
    $updated = \Illuminate\Support\Carbon::parse(config('localgoods.policies_updated'))->format('F j, Y');
    $h2 = 'font-display text-2xl font-extrabold';
    $prose = 'mt-3 max-w-[42rem] space-y-3';
    $list = 'mt-3 max-w-[42rem] list-disc space-y-2 pl-5';
@endphp

@section('content')
    <div class="wrap">
        <header class="page-head">
            <x-station-sign as="p">Privacy Policy</x-station-sign>
            <h1 class="page-title">Privacy Policy</h1>
            <p class="page-lede">What Local Goods keeps about you, why, who else sees it, and how to ask us to change it. Plain English, no small print.</p>
            <p class="mt-2 text-sm text-muted" data-last-updated>Last updated: <time datetime="{{ config('localgoods.policies_updated') }}">{{ $updated }}</time></p>
        </header>

        <div class="space-y-12 pb-12">
            <section aria-labelledby="who-heading">
                <h2 id="who-heading" class="{{ $h2 }}">Who we are</h2>
                <div class="{{ $prose }}">
                    <p>Local Goods is a student project by Finn Butler at the Catholic University of America. It is a demonstration: every business, person and transaction in it is fictional, Stripe runs in test mode, and no real money is involved.</p>
                    <p>Questions or requests about your data: <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a>.</p>
                </div>
            </section>

            <section aria-labelledby="collect-heading">
                <h2 id="collect-heading" class="{{ $h2 }}">What we collect, and why</h2>
                <p class="{{ $prose }}">We keep only what the demo needs to work. <a href="{{ route('account.data') }}" class="{{ $link }}">What We Store About You</a> shows the same thing for your own account once you are signed in.</p>
                <ul class="{{ $list }}">
                    <li><strong>Account details:</strong> your name, email address and role, a scrambled copy of your password (never the password itself), and, if you turn on two-step sign-in, its key and recovery codes, stored encrypted. Reviewers sign in with a link; we keep a scrambled copy of the link's secret part. Why: so you can sign in and see the right pages.</li>
                    <li><strong>Session IP address and browser string:</strong> each time you visit, the server's session record holds the IP address and the browser's identifying text (the "user agent") of that visit, and a note of when you last visited. Why: to keep you signed in and to stop abuse. We do not use them for advertising or profiling.</li>
                    <li><strong>Contact messages:</strong> your name, email, organisation (if you give one), who you say you are, your message, and any <code>utm_</code> campaign values from the web address you arrived on. Why: so we can reply and see which link brought you. Nothing is emailed from the form.</li>
                    <li><strong>Feedback:</strong> what you send with the Feedback button: the page you were on, category, rating, severity, comment and its status. Why: to improve the demo.</li>
                    <li><strong>Merchant applications:</strong> business name, shop address, category, contact email and your answer about independence. Why: so a person at the BID can decide. The AI only suggests.</li>
                    <li><strong>Address lookups:</strong> when you use the district address checker, a scrambled copy of what you typed and the answer. We do not keep the typed text.</li>
                    <li><strong>Spending history:</strong> credits given, purchases, payments at shops, items chosen, pay codes (stored encrypted, valid for ten minutes), refund requests and answers, and whether an employee chose to stop receiving credits (when, never why). Why: this is the money record the demo exists to show. Other people see only initials and a staff number.</li>
                    <li><strong>Decisions by staff:</strong> approvals, denials and the reasons given, kept with the staff member's role. Why: so there is a lasting record of who decided what.</li>
                    <li><strong>Sandboxes:</strong> if you press "Start my sandbox" we make a private fictional copy of the demo for you, tied to your browser by a random token (stored as a scrambled copy). It is deleted after 24 hours. To limit abuse we also count new sandboxes per IP address for an hour.</li>
                    <li><strong>Rate limits:</strong> short-lived counters keyed to your IP address or account, so no one can hammer a form or the sign-in page.</li>
                </ul>
            </section>

            <section aria-labelledby="cookies-heading">
                <h2 id="cookies-heading" class="{{ $h2 }}">Cookies and browser storage</h2>
                <p class="{{ $prose }}">Everything below is essential or a setting you chose. We use no analytics and no advertising, and nothing here tracks you across other sites.</p>
                <div class="mt-4 max-w-[52rem]">
                    <x-rtable label="Cookies and browser storage table">
                        <table data-rtable="stack" class="w-full text-left">
                            <caption class="sr-only">Cookies and browser storage used by Local Goods</caption>
                            <thead>
                                <tr class="text-sm text-muted">
                                    <th scope="col" class="px-3 py-2 font-semibold">Name</th>
                                    <th scope="col" class="px-3 py-2 font-semibold">Kind</th>
                                    <th scope="col" class="px-3 py-2 font-semibold">What it is for</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ([
                                    [config('session.cookie'), 'Cookie', 'Keeps you signed in and holds the page\'s working state. Lasts while the session does.'],
                                    ['XSRF-TOKEN', 'Cookie', 'A cross-site request forgery (CSRF) token: it stops another website from submitting a form as you.'],
                                    ['lg_sandbox', 'Cookie', 'Links your browser to your own sandbox copy. Only set if you start a sandbox.'],
                                    ['lg_sandbox_session', 'Cookie', 'The sign-in session inside your sandbox. Only set if you start a sandbox.'],
                                    ['lg-theme', 'Browser storage', 'Remembers light or dark display, if you chose one.'],
                                    ['lg-order-sound', 'Browser storage', 'Remembers whether a merchant wants a sound for new sales.'],
                                    ['lg-sale-alert-cursor', 'Browser storage', 'Remembers the newest sale a merchant has already been told about in this tab, so the pop-up does not repeat.'],
                                    ['lg-sale-alert-own', 'Browser storage', 'Remembers a sale a merchant just took themselves, so they are not shown a pop-up for it.'],
                                ] as [$name, $kind, $why])
                                    <tr class="border-t border-line/70">
                                        <th scope="row" data-primary class="px-3 py-3 font-mono text-sm font-semibold"><x-breakable :value="$name" /></th>
                                        <td data-label="Kind" class="px-3 py-3">{{ $kind }}</td>
                                        <td data-label="What it is for" class="px-3 py-3">{{ $why }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-rtable>
                </div>
            </section>

            <section aria-labelledby="ai-heading">
                <h2 id="ai-heading" class="{{ $h2 }}">AI</h2>
                <div class="{{ $prose }}">
                    <p>Local Goods was built with AI coding tools (Claude Code). AI also runs inside it, in two places:</p>
                </div>
                <ul class="{{ $list }}">
                    <li><strong>Redemption Fraud Detection</strong> gets anonymous signals only, such as the amount, the time of day and how a purchase compares with that employee's usual pattern. It clears low-risk payments automatically. It can hold a payment, and a held payment is approved only by a person at the BID. If the check fails for any reason, the payment is held, never cleared.</li>
                    <li><strong>Merchant Eligibility Matching</strong> gets a business's name, address, category and licence activity. It only suggests; a person decides every merchant.</li>
                </ul>
                <p class="{{ $prose }}"><strong>Never sent to the AI:</strong> people's names or email addresses, passwords, pay codes, card or bank details, contact messages or feedback. The items in an order, tax, refunds, fees, and whether a payment was in person or to go are left out of the fraud check too.</p>
            </section>

            <section aria-labelledby="third-heading">
                <h2 id="third-heading" class="{{ $h2 }}">Who else handles data</h2>
                <ul class="{{ $list }}">
                    <li><strong>Stripe</strong> (payments): takes card and bank details directly; we never see or store them. Test mode only.</li>
                    <li><strong>Anthropic</strong> (AI): receives only what the AI section above lists.</li>
                    <li><strong>Amazon Web Services</strong> (hosting, database and content delivery): the site, its database and the network in front of it run there.</li>
                    <li><strong>DC GIS</strong> (address lookups): the address checker and merchant applications send a shop address to the District's public address service to check it is inside the district.</li>
                    <li><strong>Cloudflare</strong> (DNS and email forwarding): routes web addresses, and forwards mail sent to hello@ and security@ to Finn.</li>
                </ul>
                <p class="{{ $prose }}"><strong>We do not sell data.</strong></p>
            </section>

            <section aria-labelledby="retention-heading">
                <h2 id="retention-heading" class="{{ $h2 }}">How long we keep things</h2>
                <p class="{{ $prose }}">Where a row says TODO, there is no rule yet. We would rather say so than invent one.</p>
                <div class="mt-4 max-w-[52rem]">
                    <x-rtable label="Retention table">
                        <table data-rtable="stack" class="w-full text-left">
                            <caption class="sr-only">What Local Goods keeps, for how long, and how it is deleted</caption>
                            <thead>
                                <tr class="text-sm text-muted">
                                    <th scope="col" class="px-3 py-2 font-semibold">What</th>
                                    <th scope="col" class="px-3 py-2 font-semibold">How long</th>
                                    <th scope="col" class="px-3 py-2 font-semibold">How it is deleted</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ([
                                    ['Contact messages', config('localgoods.contact_retention_months').' months', 'A command Finn runs by hand removes older messages, and we delete one earlier on request.'],
                                    ['Address checker lookups', config('applications.checker_lookup_days').' days', 'Purged by a command Finn runs by hand.'],
                                    ['Sandboxes', '24 hours', 'Deleted automatically, hourly and whenever a new one starts.'],
                                    ['Merchant applications', 'Until '.\Illuminate\Support\Carbon::parse(config('applications.retain_until'))->format('F j, Y').', or earlier on request', 'Deleted by a command Finn runs by hand.'],
                                    ['Session records (IP address, browser string)', 'TODO(retention): a sign-in expires after '.config('session.lifetime').' idle minutes; the deletion rule for old records is not written yet', 'TODO(retention)'],
                                    ['Feedback', 'TODO(retention): no rule yet', 'TODO(retention)'],
                                    ['Accounts', 'TODO(retention): no rule yet; deleted on request', 'TODO(retention)'],
                                    ['Spending and money records', 'TODO(retention): no rule yet. The money record is append-only on purpose, so lines are not edited or erased', 'TODO(retention)'],
                                    ['Staff decisions and their reasons', 'TODO(retention): no rule yet. Append-only on purpose', 'TODO(retention)'],
                                ] as [$what, $long, $how])
                                    <tr class="border-t border-line/70">
                                        <th scope="row" data-primary class="px-3 py-3 font-semibold">{{ $what }}</th>
                                        <td data-label="How long" class="px-3 py-3">{{ $long }}</td>
                                        <td data-label="How it is deleted" class="px-3 py-3">{{ $how }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-rtable>
                </div>
            </section>

            <section aria-labelledby="choices-heading">
                <h2 id="choices-heading" class="{{ $h2 }}">Your choices</h2>
                <div class="{{ $prose }}">
                    <p>Email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a> to see, correct or delete your data. We will reply within 30 days, and usually much sooner. Because the money record is append-only, we may be unable to erase a payment line, but we can remove what identifies you from the rest.</p>
                </div>
            </section>

            <section aria-labelledby="rest-heading">
                <h2 id="rest-heading" class="{{ $h2 }}">The rest</h2>
                <ul class="{{ $list }}">
                    <li>Local Goods is not for anyone under 18.</li>
                    <li>To report a security problem, see <a href="{{ route('security') }}" class="{{ $link }}">Security &amp; Trust</a>.</li>
                    <li>If this policy changes, we change the "Last updated" date at the top. See also the <a href="{{ route('terms') }}" class="{{ $link }}">Terms</a>.</li>
                </ul>
            </section>
        </div>
    </div>
@endsection
