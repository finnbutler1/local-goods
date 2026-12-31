@extends('layouts.adaptive')

@section('title', 'Terms · Local Goods')

{{-- Plain-English terms. "Last updated" is localgoods.pages_updated.terms.
     Keep dollar figures and percentages out: PublicClaimsTest keeps fee
     figures to the business-model pages. Never name a reviewer or BID contact. --}}
@php
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
    $email = config('localgoods.contact_email');
    $h2 = 'font-display text-2xl font-extrabold';
    $prose = 'mt-3 max-w-[42rem] space-y-3';
    $list = 'mt-3 max-w-[42rem] list-disc space-y-2 pl-5';
@endphp

@section('content')
    <div class="wrap">
        <header class="page-head">
            <x-station-sign as="p">Terms</x-station-sign>
            <h1 class="page-title">Terms</h1>
            <x-last-updated page="terms" />
            <p class="page-lede">The ground rules for using Local Goods, in plain English.</p>
        </header>

        <div class="space-y-12 pb-12">
            <section aria-labelledby="what-heading">
                <h2 id="what-heading" class="{{ $h2 }}">What this is</h2>
                <div class="{{ $prose }}">
                    <p>Local Goods is a student demonstration and prototype by Finn Butler at the Catholic University of America. Every business, person and transaction in the public demo is fictional; a real organization may join only a pilot, described under For employers below. Stripe runs in test mode, so no real money is involved, and credits have no cash value.</p>
                    <p>It is provided as is, with no warranty. It can be wrong, slow or offline, and it can change or be switched off at any time. Do not rely on it for anything real.</p>
                </div>
            </section>

            <section aria-labelledby="use-heading">
                <h2 id="use-heading" class="{{ $h2 }}">Acceptable use</h2>
                <ul class="{{ $list }}">
                    <li>Use it to look around and try it out. Do not enter real card numbers, real bank details or other people's personal information.</li>
                    <li>Do not try to turn credits into cash, work around the fraud check, break into accounts, overload the site or probe it for weaknesses outside what <a href="{{ route('security') }}" class="{{ $link }}">Security &amp; Trust</a> invites.</li>
                    <li>Do not use the shared demo sign-ins to change things for other people. Sandboxes are there for experiments.</li>
                    <li>Only invite people you're allowed to add to your organization.</li>
                    <li>We may refuse or end access to anyone who breaks these rules.</li>
                </ul>
            </section>

            <section id="employers" aria-labelledby="employers-heading" class="scroll-mt-24">
                <h2 id="employers-heading" class="{{ $h2 }}">For employers</h2>
                <p class="{{ $prose }}">An employer joins a pilot by signing up, being approved by its district's BID (or by Local Goods), and having an HR admin accept these terms. Nothing can be bought, given or charged before that.</p>
                <ul class="{{ $list }}">
                    <li><strong>A prototype:</strong> Local Goods is a student prototype. Payments run in Stripe test mode: no real money is charged or paid out, and credits have no cash value.</li>
                    <li><strong>Who may accept:</strong> only someone who can act for the organization, such as an HR director or an officer. They give their full name and job title, and we keep both with the time and the version of these terms.</li>
                    <li><strong>What the BID sees:</strong> the district's BID can see your organization's participation figures (how many staff took part, visits and spending, the same counts and totals as on its impact page), never employee names.</li>
                    <li><strong>What you can see about spending:</strong> totals for at least 5 people together, in your pages, reports and downloads. This month's totals update at most once a day, after at least 5 more people have spent, so they are not live. You agree not to try to work out what one employee spent.</li>
                    <li><strong>People you add:</strong> add only people who work for you, one by one or from a file. We need a name; a work email and a group are optional. Leave everything else out of the file.</li>
                    <li><strong>Groups and amounts:</strong> you decide who gets how much, and you are responsible for that choice. Local Goods doesn't check whether it is fair or lawful. Only your HR admins see your groups in the app. Local Goods can see them if you ask for help or if the law requires it.</li>
                    <li><strong>Monthly gifts:</strong> the app can show you last month's list again. Nobody gets anything, and nothing is charged, until an HR admin approves it.</li>
                    <li><strong>When someone leaves:</strong> mark them as left on the People page, and new credits stop. Credits you already gave stay theirs. You agree not to use their old work mailbox to get into their account.</li>
                    <li><strong>Taxes:</strong> credits you give are generally taxable wages. Payroll, tax reporting and withholding are your responsibility. The payroll report is there to help. Nothing in Local Goods is tax advice, and our receipts are not tax invoices.</li>
                    <li><strong>Fees:</strong> as described under Fees below. The employer platform fee has its own switch and is added only to a purchase the employer starts and pays for.</li>
                    <li><strong>New versions:</strong> if these terms change in substance, an HR admin accepts the new version before the organization can buy, give or invite again. Stopping never waits for that.</li>
                    <li><strong>How to stop:</strong> stop buying and giving at any time, mark people as left on the People page, ask for unspent credits back from the dashboard, or email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a> to close the organization's account.</li>
                </ul>
            </section>

            <section id="shops" aria-labelledby="shops-heading" class="scroll-mt-24">
                <h2 id="shops-heading" class="{{ $h2 }}">For shops</h2>
                <p class="{{ $prose }}">A shop joins by applying, being approved by its district's BID (or by Local Goods), setting up payouts with Stripe in test mode, and being confirmed by a person at Local Goods. Nobody can spend credits there before that.</p>
                <ul class="{{ $list }}">
                    <li><strong>What you sign:</strong> "{{ \App\Services\Districts\SignedStatement::current() }}" Only the owner, or a manager who may act for the business, signs it. If an answer turns out not to be true, we may decline the application, or suspend or close the shop.</li>
                    <li><strong>What we check:</strong> we look up your address and license number in DC's public records, and people look at your answers. Our checks are not an endorsement, and they don't replace anything DC requires of you.</li>
                    <li><strong>Tell us about changes:</strong> ask for a new name or address on your Shop Details page. The old details stay until a person approves the new ones, and your payouts wait until a person has checked the shop again. A new owner applies as a new shop.</li>
                    <li><strong>Suspending:</strong> your BID or Local Goods can suspend a shop, for example if it seems closed or its license has ended. New sales stop at once. You can read the reason on your dashboard, and a suspension can be lifted.</li>
                    <li><strong>Money you earned stays yours:</strong> a suspension or closing doesn't take it away. Refunds and corrections still apply, as they do for any shop. What you are owed is still paid. Local Goods can pause payouts while it checks something: the money stays owed to you and is sent when the pause ends. A payment held for review is still decided by a person.</li>
                    <li><strong>How to stop:</strong> email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a> to close your shop. What you are owed is still paid. To come back later, apply again.</li>
                </ul>
            </section>

            <section aria-labelledby="ai-heading">
                <h2 id="ai-heading" class="{{ $h2 }}">AI decisions and asking for a review</h2>
                <div class="{{ $prose }}">
                    <p>An AI check, Redemption Fraud Detection, looks at every payment. It can clear a low-risk payment automatically or hold one for a person. Larger payments, and several by one person within 24 hours, can also wait for a person even if the check clears them. A person at the BID or Local Goods approves or denies every payment that waits, with a reason, and the AI never makes that final call. While it waits, the shop isn't owed the money and the credits are set aside. If it isn't approved, the credits go back to the employee or the employer. The employee and the shop see the usual review time, which is not a promise, and the result, but not why the payment waited. If the check fails, the payment is held, not cleared. Merchant Eligibility Matching only suggests; a person decides every merchant. See the <a href="{{ route('privacy') }}#ai-heading" class="{{ $link }}">Privacy Policy</a> for what the AI is given.</p>
                    <p>To ask for a held payment to be reviewed, or to question a decision, email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a> with the date, the shop and the amount, or use the Feedback button once you are signed in. A person will look at it. A held payment waits for that person; it does not expire into an approval or a denial.</p>
                </div>
            </section>

            <section aria-labelledby="fees-heading">
                <h2 id="fees-heading" class="{{ $h2 }}">Fees</h2>
                <p class="{{ $prose }}">Two fees exist in the product. Both run in Stripe test mode only, so nothing here is billed for real. Amounts are shown on the page where you pay, before you pay.</p>
                <ul class="{{ $list }}">
                    <li><strong>Employer platform fee:</strong> when it is switched on, it is added to an employer's first credit purchase of a month, based on how many different employees received credits the month before. It is charged only as part of a purchase the employer starts and pays for in Stripe Checkout.</li>
                    <li><strong>BID program fee:</strong> an annual fee for a district's program. It is charged only when a BID administrator starts its Checkout, once for the program year.</li>
                    <li><strong>Nothing renews or charges automatically.</strong> We never store a card to charge later. Each charge needs someone to start it and pay.</li>
                    <li><strong>How to stop:</strong> do not start a purchase or Checkout, or cancel one that is still open. To close an account, email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a>.</li>
                    <li><strong>Refunds:</strong> an employer can ask for a refund of credits that have not been given out; a person decides it. Credits already given to an employee can't be refunded to the employer. Fees (the employer platform fee and the BID program fee) can't be refunded through the app: email <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a> and we'll review any request. Since this is test mode, no real money comes back either way.</li>
                </ul>
            </section>

            <section id="not-decided" aria-labelledby="not-decided-heading" class="scroll-mt-24">
                <h2 id="not-decided-heading" class="{{ $h2 }}">Not decided yet</h2>
                <p class="{{ $prose }}">These need a lawyer's review before Local Goods handles real money. Until then we promise nothing about them.</p>
                <ul class="{{ $list }}">
                    <li><strong>Expiry:</strong> Credits have no expiry date today. The rule for real money isn't decided.</li>
                    <li><strong>Credits nobody uses:</strong> what unclaimed-property law asks of us and of employers. That includes credits given to someone who left before they ever signed in. Today those credits stay where they are, and nobody can use them.</li>
                    <li><strong>Closing:</strong> what happens to credits if an employer or Local Goods closes.</li>
                </ul>
            </section>

            <section aria-labelledby="more-heading">
                <h2 id="more-heading" class="{{ $h2 }}">The rest</h2>
                <ul class="{{ $list }}">
                    <li>How we handle your data is in the <a href="{{ route('privacy') }}" class="{{ $link }}">Privacy Policy</a>.</li>
                    <li>We may email you about your account and what you asked for (invite links, confirming your email address, password resets, leaving an employer, a change to where you sign in, replies to your messages). These service emails can't be turned off while you have an account; the optional ones listed in the Privacy Policy can.</li>
                    <li>Local Goods is not for anyone under 18.</li>
                    <li>We may change these Terms; the "Last updated" date above will change when we do. Using Local Goods after that means you accept the new version.</li>
                    <li>Questions: <a href="mailto:{{ $email }}" class="{{ $link }}">{{ $email }}</a>.</li>
                </ul>
            </section>
        </div>
    </div>
@endsection
