@extends('layouts.adaptive')

@section('title', 'Privacy Policy · Local Goods')

{{-- Plain-English privacy policy. The "Last updated" date is its own config value
     (localgoods.pages_updated.privacy). The cookie and storage
     list below is checked against a list in PrivacyPolicyPageTest: add a new
     cookie or storage key to both. Never name a reviewer or BID contact here.
     Every period in the retention table comes from config (retention.php,
     localgoods.php, session.php, reviewers.php); the daily purges that keep
     it true are scheduled in routes/console.php. No TODO text on a public
     page (NoTodoOnPublicPagesTest). --}}
@php
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $email = config('localgoods.contact_email');
    $h2 = 'font-display text-2xl font-extrabold';
    $prose = 'mt-3 max-w-[42rem] space-y-3';
    $list = 'mt-3 max-w-[42rem] list-disc space-y-2 pl-5';
    $tz = config('reviewers.timezone');
    $day = fn ($date) => \Illuminate\Support\Carbon::parse($date, $tz)->format('F j, Y');
    $years = config('retention.financial_record_years');
    $daily = 'Deleted automatically every day.';
    // Where sign-in sessions live follows the session driver. The live site
    // uses the database driver (.ebextensions/laravel.config), which stores no
    // IP address or browser string (App\Services\Auth\SessionRecords, ADR 0049).
    $sessionDriver = config('session.driver');
    $idle = config('staff_session.idle_minutes');   // App\Support\StaffTimeout, ADR 0056
    $max = config('staff_session.max_hours');
    $sessionRow = match ($sessionDriver) {
        'database' => ['Sign-in session records on our server', 'Deleted at once when you log out. Expired records: '.lcfirst($daily).' Automatic database backups keep a copy for 7 days.'],
        'file' => ['Sign-in session files on the server', 'Expired files: '.lcfirst($daily)],
        default => ['Sign-in sessions (an encrypted cookie in your browser)', 'Nothing is kept on our server; the cookie stops working after that.'],
    };
@endphp

@section('content')
    <div class="wrap">
        <header class="page-head">
            <x-station-sign as="p">Privacy Policy</x-station-sign>
            <h1 class="page-title">Privacy Policy</h1>
            <x-last-updated page="privacy" />
            <p class="page-lede">What Local Goods keeps about you, why, who else sees it, and how to ask us to change it. Plain English, no small print.</p>
        </header>

        <div class="space-y-12 pb-12">
            <section aria-labelledby="who-heading">
                <h2 id="who-heading" class="{{ $h2 }}">Who we are</h2>
                <div class="{{ $prose }}">
                    <p>Local Goods is a student project by Finn Butler at the Catholic University of America. It is a demonstration: every business, person and transaction in the public demo is fictional, Stripe runs in test mode, and no real money is involved. A real organization may join a pilot (see Employer applications below); its payments run in Stripe test mode too.</p>
                    <p>Questions or requests about your data: <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a>.</p>
                </div>
            </section>

            <section aria-labelledby="collect-heading">
                <h2 id="collect-heading" class="{{ $h2 }}">What we collect, and why</h2>
                <p class="{{ $prose }}">We keep only what the demo needs to work. <a href="{{ route('account.data') }}" class="{{ $link }}">What We Store About You</a> shows the same thing for your own account once you are signed in.</p>
                <ul class="{{ $list }}">
                    <li><strong>Account details:</strong> your name and email address, whether it is a reviewer (judge) account, a scrambled copy of your password (never the password itself), and, if your account uses two-step sign-in, its key and recovery codes, stored encrypted. Staff accounts (HR admins, BID admins and Local Goods) must use it; for employees and shops it is optional. The shared demo logins don't use it. Why: so you can sign in and see the right pages, and so that, once two-step sign-in is set up, a stolen password alone isn't enough.</li>
                    <li><strong>Reviewer and judge accounts:</strong> name, email address, reviewer type, when the account was invited and last used, and a scrambled copy of the sign-in link's secret part. Why: so reviewers could look around and send feedback during judging.</li>
                    <li><strong>Organization memberships:</strong> which organizations your sign-in belongs to (the platform, a district, an employer or a shop), your role there, who added you and when, and, if access is removed, who removed it, when, and the short reason they gave (you can see it on What We Store About You). Why: so you see and manage only your own organization's pages.</li>
                    <li><strong>Invitations:</strong> when someone invites you, the email address they typed, the role and organization, who made the invite, when it was made, used, revoked or expires, and a scrambled copy of the link's secret part (never the link itself, and the copy is cleared once the link is used or revoked). If an invite gave back access that had been removed, it also keeps that removal's date, who did it and the reason given. When email is on, the invite link is also emailed to that address, with a second secret part only the email carries (kept only as a scrambled copy, cleared with the other): opening the emailed link confirms the address is yours. Why: so an invite works once, for one person, and there is a record of who gave access to whom.</li>
                    <li><strong>Email:</strong> {{ \App\Support\EmailDelivery::active() ? 'We send email through Amazon SES.' : 'Email is not switched on yet, so nothing is emailed today. Once it is, we send it through Amazon SES.' }} Essential emails, which you can't turn off: invite links, a link to confirm the email address of a new account or a shop's application, password reset links, replies to messages you sent us, a link to confirm an email address you add, and notices when you leave an employer or when where you sign in changes. If you decide payments for a BID or Local Goods, also reminders that payments are waiting: how many, in which district and the longest wait, with no names, shops or amounts. Optional emails, which you can turn off on Your account or with the link in each one: decisions on an application to join, changes to the employer terms, and word that a payment that waited for a person has been decided. That one gives only the date of the payment, never the shop, the amount or the decision. We keep a short send log (which kind of email, to which sign-in or a scrambled form of the address, when, and whether it went; never the address itself or the text), a list of the optional emails you turned off (by a scrambled form of your address), whether a new account has confirmed its email address, and replies to contact messages with who sent them. Emails have no tracking pixels, no tracked links and no images, and no link we send contains your email address. Never to demo or sandbox addresses. Why: so you get your invite and reset links, and so we can show that an email went.</li>
                    <li><strong>Employee records:</strong> employees' names (fictional in the demo), staff numbers and employer, the monthly group HR put them in (if any), when HR marked them as having left or come back and which HR admin did, and whether one chose to stop receiving credits. Why: so the right people get credits, and new ones stop when someone leaves. Other people see only initials and a staff number.</li>
                    <li><strong>Lists an employer uploads:</strong> we read the names, work emails and groups in the file once, and never keep the file. We don't read other columns. While HR checks the list, the rows sit in that HR admin's browser page, encrypted, for up to {{ \App\Services\Roster\ListUpload::MINUTES }} minutes. Once HR adds a person we keep their name and group, and their work email only until their invite is made. Why: so HR can add many people at once.</li>
                    <li><strong>An email address of your own:</strong> an employee can add one, so they can still get in after leaving a job. We keep it, when you confirmed it, and when we stopped sending links to your work address. If you ask Local Goods to move your sign-in instead, we keep the new address, the dates and who confirmed it. Your employer never sees the address, or that you added one. If you ask for a move, we ask your employer only to confirm that you left. Why: so your credits stay reachable by you, and not by whoever holds your old work mailbox.</li>
                    @if ($sessionDriver === 'database')
                        <li><strong>Your sign-in session:</strong> a record on our server, deleted when you log out. It holds who you are signed in as, when you signed in, when you were last active and the page's working state{{ config('session.encrypt') ? ' (stored encrypted)' : '' }}, not your IP address or browser string. Your browser's cookie holds only the record's reference number. Signed-out visits and sandboxes get a record too, without an account. Staff are signed out after {{ $idle }} minutes without activity, and {{ $max }} hours after signing in. While a staff page is open, it tells our server that someone is typing, clicking or scrolling, at most once a minute, never what. A form not yet sent stays in your browser's page only; we never receive it. Why: to keep you signed in, and so logging out or changing your password really ends old logins.</li>
                    @else
                        <li><strong>Your sign-in session:</strong> {{ $sessionDriver === 'file' ? 'kept as a file on our server' : 'kept in an encrypted cookie in your browser, not on our server' }}. It holds who you are signed in as and the page's working state, not your IP address or browser string. Why: to keep you signed in.</li>
                    @endif
                    <li><strong>Contact messages:</strong> your name, email, organisation (if you give one), who you say you are, your message, and any <code>utm_</code> campaign values from the web address you arrived on. Why: so we can reply and see which link brought you. Your message is never forwarded anywhere; if we reply from the app, the reply, who sent it and when are kept with your message.</li>
                    <li><strong>Feedback:</strong> what you send with the Feedback button: the page you were on, category, rating, severity, comment and its status. Why: to improve the demo.</li>
                    <li><strong>Merchant applications:</strong> the district you apply to; the shop's trading name, legal name, DC business license number, address and category; your name, whether you are the owner or a manager, and a business email and phone; your answers about the number of locations, franchises, outside control and where the owner is based, and anything you add. You sign a statement ("{{ \App\Services\Districts\SignedStatement::current() }}"): we keep the exact answers you signed for, the wording and the time. We also keep the matched address and its map position (latitude and longitude) from DC GIS and whether it is inside the district; what each automatic check found (passed, failed or not checked) and when; the AI's eligibility suggestion, its reasoning and confidence; each step and who took it; the checklist and reasons of the person who decides; and a scrambled copy of the private status link. Why: so a person at the BID, and then a person at Local Goods, can decide whether a shop is real, independent and inside the district. The AI only suggests.</li>
                    <li><strong>A legal name that is a person's name:</strong> if you run a shop in your own name, its legal name may be your name. Only three can see it, along with the license number: you (signed in as the shop, or with your application's private link), your district's BID, and Local Goods. Employees, employers, judges and the public never can, and it is left out of our alerts and audit log. Your <em>trading</em> name is public, so don't use your own name there unless you want people to see it.</li>
                    <li><strong>Employer applications:</strong> organization name, district, office address, approximate headcount, the contact's full name, job title and work email, and when they ticked "I understand this is a prototype in Stripe test mode with no real money" and "I can act for this organization" (the attestation), with the version of the employer terms shown; the matched office address and its map position from DC GIS; each step and who took it; a decline reason, if any; and a scrambled copy of the private status link. No AI is asked anything about it. Why: so the district's BID, or Local Goods, can decide, and there is a record of who said they could act for the organization.</li>
                    <li><strong>Employer terms acceptances:</strong> when an HR admin accepts the employer terms: the full name and job title they typed, their sign-in, the time and the terms version. Kept as a history, so a new version never overwrites an earlier acceptance. Why: a record that someone who said they could act for the organization accepted the terms.</li>
                    <li><strong>What a BID sees about an employer:</strong> the district's BID can see each employer's participation figures in its district (the same counts and totals as on its impact page: how many staff took part, visits and spending), never employee names. Employers are told this on the sign-up form and in the employer terms. The BID's report for a month or quarter names new shops, never an employer.</li>
                    <li data-payroll-records><strong>Payroll records of an employer's gifts:</strong> for each gift, who covers the employee's tax (the employee or the employer). If HR types one, the number that person has in the employer's own payroll system. And any correction HR records after a gift: a changed choice, a gift given by mistake, or an amount repaid outside Local Goods and the day, with which HR admin recorded it. Why: so the employer can add the credits to payroll correctly. Only that employer's HR admins see these in the app. Local Goods can see them if the employer asks for help or if the law requires it. The employee sees who covers the tax on their own gifts. We never ask for Social Security numbers, salaries, tax forms or bank details, and there is nowhere to type a note. If a building gives you credits, none of this is kept about you.</li>
                    <li><strong>What an employer sees about its employees:</strong> your initials and staff number, the credits it gave you and when, its own payroll records of them, the group it put you in, when it marked you as having left, and whether you chose to stop receiving credits. Only your employer's HR admins see its groups in the app. Local Goods can see them if your employer asks for help or if the law requires it. Groups are in no report, and the BID never sees them. About spending it sees only totals for at least 5 people together: never your balance, which shops you used or what you bought. This month's totals update at most once a day, and only after at least 5 more people have spent. If a payment isn't approved and the credits go back to your employer, it sees the amount and the date, not whose payment it was. Why: so your employer can see that the program works, in a way designed to keep one person's spending private.</li>
                    <li><strong>Address lookups:</strong> when you use the district address checker, a scrambled copy of what you typed and the answer (matched address and map position); we do not keep the typed text. For the Apply form we keep the address as typed, with the answer, and the same for the employer sign-up form.</li>
                    <li><strong>Merchants:</strong> trading name, legal name, license number, address and map position, category, menu, and the Stripe account id that receives their payouts; any request for a new name or address, with the old and new details and the decision; and each time a person checked, suspended, reopened or closed the shop or paused its payouts, with who, when and why. The shop can read the reason. Employees see only that a shop isn't taking credits, never why.</li>
                    <li><strong>Spending history:</strong> credits given, purchases, payments at shops, items chosen, pay codes (stored encrypted, valid for ten minutes, with whether the shop scanned or typed the code and how long the payment check took), refund requests and answers, and whether an employee chose to stop receiving credits (when, never why). Why: this is the money record the demo exists to show. Other people see only initials and a staff number.</li>
                    <li><strong>Camera:</strong> only a shop's Counter page can ask for the camera, and only after someone presses Scan code. The picture is read on that device to find the pay code. No picture is saved or sent to us, only the code. The camera turns off after a scan, after a minute, or when the page is left. A shop can always type the code instead.</li>
                    <li><strong>Decisions by staff and audit logs:</strong> approvals, denials and the reasons given, kept with the staff member's role, and logs of changes to fee settings, partnerships, a district's program settings and employees' credit choices. If a payment waited for a person, its employee and shop see that it waited, the usual review time and the result, never why it waited or the reason given. Why: so there is a lasting record of who decided or changed what.</li>
                    <li><strong>Admin audit log:</strong> a list of what staff do: decisions about money, changes to settings, invites and access, and staff sign-ins, sign-outs and failed tries. For everyone it also lists using an invite, a shop cancelling a held payment, turning two-step sign-in on or off, new or used recovery codes, and downloading a spreadsheet. Each line holds the time, the account's number and role, what was done, which record it was about, and a few fixed details such as an amount or the old and new limit. It never holds a password, code, key, link, card or bank detail, name, email address, IP address or message someone typed. Only Local Goods can open it, and the page shows people as initials. Why: so there is a record of who did what if something goes wrong.</li>
                    <li><strong>Sandboxes:</strong> if you press "Start my sandbox" we make a private fictional copy of the demo for you, tied to your browser by a random token (stored as a scrambled copy). It is deleted after 24 hours. To limit abuse we also count new sandboxes per IP address for an hour.</li>
                    <li><strong>Rate limits:</strong> short-lived counters keyed to your IP address or account (for sign-in attempts, one count for the account, or for the email address typed when no account has it, and another for the IP address), so no one can hammer a form or the sign-in page. Each lasts from a minute to a day.</li>
                    <li id="browsing" class="scroll-mt-24"><strong>Shops you look at and what you search for: not recorded.</strong> If you spend credits here, we don't keep which shops you open on Explore, what you search for, or where you are. The search runs on your own device and what you type is never sent to us. If you follow an old link that has a search in it, our server reads it once to send you to the right page, and doesn't keep it. Our web server keeps two logs. One says that one of these pages was opened, when, and from which IP address, but not which shop. The other, used to check that the site is healthy, has the time, the IP address, whether the page worked and how long it took, but not which page. Error reports for these pages leave out the address, the message and who was signed in. Our Feedback form sends the kind of page you were on, never which shop. Amazon CloudFront, which delivers the site, keeps a count of how often each address was asked for, which can include a shop's page, for up to 60 days. It is only a count, with nothing about who asked, and it can't be turned off. When you get a pay code or pay, we do record the shop, because that moves your credits.</li>
                    <li data-directions-privacy><strong>Directions:</strong> on a real shop's page, the directions link opens Google Maps with the shop's address. Google isn't told which page you came from, and nothing is sent to Google unless you press the link. After that, Google's own privacy policy applies. Fictional shops have no directions link.</li>
                    <li><strong>Logs:</strong> the server keeps log files: <code>scheduler.log</code> and <code>retention.log</code> (when scheduled jobs ran, and counts), <code>demo-activity.log</code> (what the fictional demo generator did), <code>reminders.log</code> (when reviewers were reminded, and counts), <code>alerts.log</code> and a small error list (when the site checked itself, and where in our code an error happened, never its message or who was signed in) and <code>laravel.log</code> (error reports, which can include details of the request that failed). The web server in front of the app logs each request with the visitor's IP address, without the shop or search on the pages named above. Amazon CloudFront, which delivers the site, has its access logging turned off. Why: to find and fix problems.</li>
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
                                    ['request_key', 'Cookie', 'Only set if you send an application twice while the first is still being checked, so the waiting page can show you its private link. Lasts 10 minutes.'],
                                    ['lg_sandbox', 'Cookie', 'Links your browser to your own sandbox copy. Only set if you start a sandbox.'],
                                    ['lg_sandbox_session', 'Cookie', 'The sign-in session inside your sandbox. Only set if you start a sandbox.'],
                                    ['lg-theme', 'Browser storage', 'Remembers your theme choice: light, dark or match my device.'],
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
                    <li><strong>Redemption Fraud Detection</strong> gets anonymous signals only, such as the amount, the time of day and how a purchase compares with that employee's usual pattern. It can clear a low-risk payment automatically or hold it, and a held payment is approved only by a person at the BID or Local Goods. Separately, and without AI, Local Goods adds up what an employee paid in the last 24 hours; larger payments, or several close together that add up, wait for a person too. The total is kept with the payment, and the AI isn't told. If the check fails for any reason, the payment is held, never cleared.</li>
                    <li><strong>Merchant Eligibility Matching</strong> gets a business's name, address, category and licence activity. From a shop's application it gets only the trading name, address and category. It only suggests; a person decides every merchant.</li>
                </ul>
                <p class="{{ $prose }}"><strong>Never sent to the AI:</strong> people's names or email addresses, passwords, pay codes, an employer's groups or who left a job, payroll numbers, who covers the tax or payroll corrections, card or bank details, contact messages or feedback; or, from a shop's application, the legal name, license number, signed statement, any other answer, or what DC's license records say. The items in an order, tax, refunds, fees, and whether a payment was in person or to go are left out of the fraud check too.</p>
            </section>

            <section aria-labelledby="third-heading">
                <h2 id="third-heading" class="{{ $h2 }}">Who else handles data</h2>
                <ul class="{{ $list }}">
                    <li><strong>Stripe</strong> (payments): takes card and bank details directly; we never see or store them. Test mode only.</li>
                    <li><strong>Anthropic</strong> (AI): receives only what the AI section above lists.</li>
                    <li><strong>Amazon Web Services</strong> (hosting, database and content delivery): the site, its database and the network in front of it run there.</li>
                    <li><strong>DC GIS</strong> (address lookups): addresses typed into the address checker, the Apply form and, when it's open, the employer sign-up form are sent to the District's public address service to check whether they are inside the district. Nothing else about you goes with them. The license number on a shop's application, or on its request for a new name or address, is sent to the District's public license records. We compare the status, address and names on DC's record with yours and keep only the result, such as "the name fits". The names DC sends back are never saved or shown.</li>
                    <li><strong>Amazon SES</strong> (email, part of Amazon Web Services, in its us-east-1 region): delivers the emails listed above. It receives the address and the email itself, and keeps its own list of addresses that bounced or marked our email as spam, so it doesn't send to them again.</li>
                    <li><strong>Cloudflare</strong> (DNS and email forwarding): routes web addresses, and forwards mail sent to hello@ and security@ (including replies to our emails) to Finn.</li>
                </ul>
                <p class="{{ $prose }}"><strong>We do not sell data.</strong></p>
            </section>

            <section aria-labelledby="retention-heading">
                <h2 id="retention-heading" class="{{ $h2 }}">How long we keep things</h2>
                <p class="{{ $prose }}">Rows that say "Deleted automatically" are enforced by jobs that run on the server every day and record only how many rows they removed.</p>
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
                                    [$sessionRow[0], 'Until the sign-in expires: '.config('session.lifetime').' minutes without a visit. Staff: '.$idle.' minutes without activity, and at most '.$max.' hours', $sessionRow[1]],
                                    ['Rate-limit counters', 'A minute to a day, depending on the form', 'Expired counters: '.lcfirst($daily)],
                                    ['Address lookups (checker and Apply form)', config('retention.address_lookup_days').' days', $daily],
                                    ['Contact messages and our replies to them', config('localgoods.contact_retention_months').' months', $daily.' A reply goes with its message. Sooner on request.'],
                                    ['Email send log (kind of email, sign-in or scrambled address, time, whether it went)', config('retention.email_send_days').' days', $daily],
                                    ['Optional emails you turned off (by a scrambled form of your address)', 'Until you turn them back on', 'Deleted when you turn the email back on on Your account, or on request.'],
                                    ['A note that a form was sent, so one sent twice is done once (your account number, or a scrambled code for your browser session if you are not signed in, which form, a scrambled copy of what was asked, the number of the record it made)', config('retention.form_submission_days').' days', $daily],
                                    ['A request to add a personal email or move your sign-in (the new address, dates, who confirmed it; never the payments you name as proof)', config('retention.sign_in_email_change_days').' days after it is finished, stopped or runs out', $daily],
                                    ['A work email from an employer\'s uploaded list', 'Until that person\'s invite is made or they leave, and at most '.config('retention.invite_email_days').' days', $daily],
                                    ['An email address of your own that you added to sign in', 'As long as the account exists', 'Deleted with the account, or on request.'],
                                    ['An employer\'s groups, and when someone left or came back', 'Kept for '.$years.' years with the money records they explain', 'Not deleted by any job. On request we remove what identifies you.'],
                                    ['Who covers the tax on a gift, and an employer\'s payroll corrections', 'Kept for '.$years.' years with the gifts they explain', 'Not deleted by any job. The employer still needs that year\'s totals after someone leaves. On request we remove what identifies you.'],
                                    ['An employee\'s number in their employer\'s payroll system', 'While they work there, then until the end of the year after they left or their access was removed', $daily.' It stays that long so the employer can fix the last year\'s payroll. HR can clear it sooner.'],
                                    ['Password reset links (a scrambled copy)', config('auth.passwords.users.expire').' minutes; used once', 'Cleared as soon as it is used. Expired ones: '.lcfirst($daily)],
                                    ['Counts of errors in the app (where in our code, which kind of page, how many; nothing about you)', config('retention.app_error_days').' days', $daily],
                                    ['Records of problems with the site and the alert emails about them (what kind, when, whether it went; nothing about you)', config('retention.alert_months').' months after the problem is fixed or the email is sent', $daily.' A problem that is still open stays until it is fixed.'],
                                    ['Feedback', config('retention.feedback_months').' months', $daily.' Sooner on request.'],
                                    ['Merchant applications that were declined or never finished: answers, signed statement, checks and steps', config('retention.application_months').' months after the last step (a decision, or when it was sent). The shop\'s legal name and license number go too', $daily.' Sooner on request. The fictional sample applications stay.'],
                                    ['The application of a shop that joined, and the shop\'s legal name, license number, requests for changes, checks and suspensions', 'As long as the shop is here, then '.$years.' years after it leaves', $daily.' The trading name stays on the money records.'],
                                    ['Merchant applications sent before these rules', 'Applications sent on or before '.$day(config('retention.applications_promised_until')).' are deleted once that date has passed, as first promised. Later ones with no signed statement: '.config('retention.application_months').' months after the last step, even if the shop joined', $daily.' Sooner on request.'],
                                    ['Employer applications and their steps', 'Declined: '.config('retention.application_months').' months after the decision. Never decided: '.config('retention.application_months').' months after it was sent. Approved but no HR admin ever set up a sign-in: '.config('retention.employer_application_abandoned_days').' days after the invite expired. Once an HR admin has signed in: kept with the employer record', $daily.' Sooner on request. The employer an approval created stays.'],
                                    ['Employer terms acceptances (name, job title, time, version)', 'Kept with the employer: '.$years.' years if money moved, as money records are', 'Append-only, like the money record.'],
                                    ['Sandboxes', '24 hours', 'Deleted automatically, hourly and whenever a new one starts.'],
                                    ['Accounts', 'As long as the account exists', 'Deleted on request: email '.$email.'.'],
                                    ['Organization memberships', 'As long as the account exists', 'Deleted with the account. A removed membership, with the reason given, is kept '.$years.' years if it touched money (you made or approved a purchase, allocation, payment, payout, correction or decision there, or your wallet or shop had money in it), otherwise '.config('retention.membership_removed_months').' months, then deleted.'],
                                    ['Invitations', 'An unused invite: '.config('retention.invitation_days').' days after it expired or was revoked. A used one: as long as the membership it made exists', $daily.' The link\'s scrambled copy is cleared as soon as it is used or revoked.'],
                                    ['Reviewer and judge accounts', 'Switched off after judging ended on '.$day(config('reviewers.judging_ends_at')).'. Names and email addresses removed on or after '.$day(config('retention.reviewers_anonymize_after')), 'Anonymized by Finn with a one-off command: the account stays, with no name or email, so feedback and review records still add up. Sooner on request.'],
                                    ['Spending and money records (credits, purchases, payments, items, pay codes, payouts, refunds)', 'Kept for '.$years.' years for accounting and fraud prevention', 'The money record is append-only, so lines are not edited or erased before then. On request we remove what identifies you from the rest.'],
                                    ['Staff decisions, their reasons, and audit logs', 'Kept for '.$years.' years for accounting and fraud prevention', 'Append-only, like the money record.'],
                                    ['Admin audit log: staff sign-ins, sign-outs and failed tries, and downloads', config('retention.audit_sign_in_months').' months', $daily],
                                    ['Admin audit log: everything else in it (money, settings, access, passwords and two-step sign-in)', 'Kept for '.$years.' years for accounting and fraud prevention', 'Lines are only added, never edited. An account\'s number stays on its lines after the account is deleted.'],
                                    ['Log files on the server', 'Until the app is next deployed, which replaces its folder, or the server is replaced', 'Error reports are also copied to the server\'s system log, which, like the web server\'s own logs, the server rotates and removes. Everything is gone when the server is replaced. CloudFront access logging is off.'],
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
                    <p>Optional emails (decisions on an application to join, changes to the employer terms, word that a payment that waited has been decided) can be turned off on Your account or with the link at the bottom of each one. Invite links, confirm-your-email links, password reset links and replies to your messages always come.</p>
                    <p>Email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a> to see, correct or delete your data, including your whole account. We will reply within 30 days, and usually much sooner. Because the money record is append-only and kept for {{ $years }} years, we may be unable to erase a payment line, but we can remove what identifies you from the rest. If you worked for an employer here, its gifts to you and its payroll corrections stay too, without your name, because it still needs that year's totals.</p>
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
