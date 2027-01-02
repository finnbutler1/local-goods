@extends('layouts.adaptive')

@section('title', 'Questions and Answers · Local Goods')

@php
    use App\Support\EmployerPlatformFee;

    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';

    // Each answer is one or more short paragraphs; HTML is written here by us, never from user input.
    $groups = [
        'employees' => ['For employees', [
            ['Where can I spend my credits?', [
                'At any approved independent business inside the district: cafés and restaurants, but also shops (a bookshop, a florist, a hardware store) and services (a barber, a salon, a dry cleaner, a gym). Chains and franchises do not qualify. Explore, the first page after you sign in, lists every business you can pay. Press one to see where it is and to pay.',
            ]],
            ['How is the list of shops ordered?', [
                'Kinds of shop take turns, then A to Z: one place to eat, one shop, one service, and so on. No shop can pay to be higher. "New to you" is up to three shops you have not paid yet, in the same order, and "Pay in person again at" is the last three you paid.',
            ]],
            ['Does Local Goods record which shops I look at?', [
                'No. We do not record what you search for, which shops you look at or where you are. Searching happens on your own device and is never sent to us. We do record payments and pay codes, because they move your credits. The <a href="'.e(route('privacy')).'#browsing" class="'.$link.'">Privacy page</a> says what our web server and Amazon CloudFront still count.',
            ]],
            ['How do I pay?', [
                'Two ways, both in the app. Order to go: open the business\'s page, choose from its menu or enter an amount, and send the order. Pay in person: open the business\'s page, enter the amount and get a pay code, and the business scans it from your phone or types its 6 characters. A code works once and expires after 10 minutes. The scan uses the business\'s camera, never yours, and no picture is kept.',
            ]],
            ['What does "Waiting for a person" mean?', [
                'Every payment is checked before any money moves. Sometimes the check holds one back, and larger payments, or several close together that add up, always wait for a person. It does not mean anything is wrong. A person at the BID or Local Goods then looks at it and decides. While it waits, your credits are set aside and the shop has not been paid. If it is not approved, they go back to you or your employer.',
                'You can see how long it has waited and, once there have been enough reviews, how long they usually take. When it is decided, your wallet says so and we email you, unless you turned that off. If you are at the counter, you can pay another way and ask the shop to cancel the waiting payment: your credits come back at once.',
            ]],
            ['Do credits expire? What happens to unspent credits?', [
                'Credits have no expiry date today. The rule for real money isn\'t decided. Credits already in your wallet stay yours to spend, even if you stop receiving new ones, and today Local Goods charges nothing for leaving them unspent. An employer can ask for a refund of credits it has not given out.',
            ]],
            ['What happens to my credits if I leave my job?', [
                'Credits already in your wallet stay yours, and you can keep spending them. New ones stop.',
                'Before you go, add <a href="'.e(route('sign-in-email')).'" class="'.$link.'">an email address of your own</a>. Once your employer marks you as having left, links that open your account no longer go to your work address. Your employer never sees the address you add. If you are already locked out, <a href="'.e(route('contact')).'" class="'.$link.'">contact us</a>. We may be able to move your sign-in: it takes some checks and at least two weeks. If we can\'t, your credits stay in your wallet.',
                'If you left before you ever signed in, nobody can use those credits today. What should happen to them is not decided yet.',
            ]],
            ['Do I pay tax on credits?', [
                'Generally yes: credits from an employer are usually taxable wages, so they may show on your pay stub, and tax may come out of your regular pay. Your employer\'s payroll decides how, so ask them if you have a question. This is not DC sales tax, which shops charge. It is general information, not tax advice.',
            ]],
            ['Can I opt out of receiving credits?', [
                'Yes. Open <a href="'.e(route('employee.credits')).'" class="'.$link.'">Receiving Credits</a> in your account menu to stop (or start again) at any time. Your employer sees only that you opted out, never why.',
            ]],
            ['Can my employer see what I buy?', [
                'No. Your employer sees the credits it gave you, any group it put you in, and totals for at least 5 people together. It never sees your balance, the shops you used or what you bought.',
            ]],
        ]],
        'employers' => ['For employers', [
            ['What does it cost an employer?', [
                'The credits you buy are the cost of the perk: every dollar you buy goes to your staff to spend. On top of that there is a platform price per participating employee (staff who received credits the month before), added to the first credit purchase of each month. Today: '.e(EmployerPlatformFee::status()).'. You see the exact amount before you pay.',
                'There is nothing else to pay over time. Nothing renews by itself, and we never keep a card to charge later. Your Billing page lists every purchase, fee and refund, with a receipt to print.',
            ]],
            ['How does an employer join?', [
                \App\Http\Middleware\EnsureEmployerSignupEnabled::enabled()
                    ? 'With an office inside a participating district, <a href="'.e(route('employers.apply')).'" class="'.$link.'">sign up your organization</a>. Give the office address, your name and job title, and confirm you can act for the organization. The district\'s BID, or Local Goods, reviews it. Once approved, you set up your HR admin sign-in from your private status link and accept the employer terms before buying or giving any credits. It is a pilot in Stripe test mode: no real money.'
                    : 'Today Local Goods sets up each employer itself. A sign-up form is built for when a district is ready to run a pilot, but it is switched off for now. To talk about joining, use the Contact page.',
                'The district\'s BID can see your organization\'s participation figures (counts and totals, never names). An HR admin accepts the <a href="'.e(route('terms')).'#employers" class="'.$link.'">employer terms</a> on the organization\'s behalf.',
            ]],
            ['Can I give credits to some people and not others?', [
                'Yes. You choose who gets credits and how much. You can also make groups, each with its own monthly amount. Only your HR admins see your groups in the app. Local Goods can see them if you ask for help or if the law requires it. Groups are in no report, and the AI never gets them. Staff who opt out are left out automatically.',
                'Each month, Repeat Last Month shows the same list again with today\'s amounts. Nobody gets anything until an HR admin approves it.',
            ]],
            ['Can I add many people at once?', [
                'Yes, up to 200 at a time from a CSV file. Only a name is needed; a work email and a group are optional. You check every row before anything is saved, and we don\'t keep the file.',
            ]],
            ['What happens when someone leaves?', [
                'Press "They\'ve left" on the People page. New credits stop, and an open invite is cancelled. Credits you already gave stay theirs: you can\'t take them back, and we don\'t tell you whether any are left.',
            ]],
            ['Can I get my money back?', [
                'You can ask for a refund of credits you have not given out. A person at Local Goods decides and tells you why. It goes back to the card that paid, newest payment first. Credits already given to employees can\'t be refunded. For a fee, email us and a person will look at it.',
            ]],
            ['How are credits taxed?', [
                'Credits you give are generally taxable wages, so add them to payroll. The employee already has the credits: payroll adds the amount to taxable wages and doesn\'t pay it again in cash. When you give credits, you say who covers the employee\'s tax: it comes out of their pay, or you cover it (a gross-up).',
                'The Payroll &amp; Tax page has a file for your payroll, a year-end summary to check against your records, and a one-page sheet for your accountant. Its cost figures are estimates. We never collect, hold, file or pay payroll tax, and we don\'t give tax advice: check with your payroll provider or tax advisor.',
            ]],
            ['Can I see how the credits are used?', [
                'Yes, in totals. Reports for a month or quarter show how much was spent, how many employees took part, how many shops they used and what kinds of shop. You can print them, save them as a PDF or download them as a spreadsheet.',
                'You never see what one person spent. Spending shows only once enough people have spent, and this month\'s total updates at most once a day, after at least 5 more people have spent. That is why it isn\'t live. A finished month is complete from the 5th of the next month.',
            ]],
        ]],
        'buildings' => ['For residential buildings', [
            ['Can a residential building give credits to its residents?', [
                'Not yet: no real building can join. '.e(\App\Enums\OrganizationKind::EARLY).' <a href="'.e(route('contact')).'" class="'.$link.'">Contact us</a>.'.(\App\Services\Sandbox\Sandbox::enabled() ? ' You can try it with two fictional buildings in <a href="'.e(route('sandbox.show')).'" class="'.$link.'">Try It Yourself</a>, as the building manager or as a resident.' : ''),
            ]],
            ['What would a building see about its residents?', [
                'Initials and a number, who accepted an invite, and the credits it gave. Spending shows only as totals for at least 5 residents together. It never sees a shop, a payment, a balance or what one resident spent, and we never ask for a unit number, rent or income.',
            ]],
            ['Was the AI tested on residents\' payments?', [
                e(\App\Enums\OrganizationKind::AI_NOTICE.' '.\App\Enums\OrganizationKind::WHO_DECIDES),
            ]],
        ]],
        'businesses' => ['For businesses', [
            ['What does it cost a business?', [
                'Joining costs nothing, and there is no fee for a business today. You are paid for each sale through Stripe once it clears.',
            ]],
            ['Which businesses qualify?', [
                'An independent business inside the district: owned and operated locally, with five or fewer locations, and not a franchise. If ownership cannot be established from public sources, it is labeled undetermined. An AI only suggests an answer and shows its reasoning and confidence. A person at the BID or Local Goods decides every application. <a href="'.e(route('apply')).'" class="'.$link.'">Apply to join</a>.',
            ]],
        ]],
        'bids' => ['For BIDs', [
            ['What does a BID pay?', [
                'A BID pays an annual program fee, set by the number of member businesses in its district. It is charged in Stripe test mode only for now. A BID also gets a view of how much is spent at independent businesses in the district, in counts and totals, never by person. See <a href="'.e(route('who-does-what')).'" class="'.$link.'">who does what</a>.',
            ]],
        ]],
        'money' => ['Money and safety', [
            ['How does Local Goods use AI?', [
                'In two places. Merchant Eligibility Matching suggests whether a business meets the independence rule. Redemption Fraud Detection scores each payment and holds unusual ones; it sees anonymous signals only, no names, and any failure means hold, never approve. A person at the BID or Local Goods decides every shop and every held payment. Small payments go through without one if the AI finds nothing wrong. Larger ones always wait for a person.',
            ]],
            ['Is this real money?', [
                'No. Local Goods is a working prototype running on Stripe test mode. The public demo\'s businesses, people and transactions are fictional. An organization in a pilot is real, but its payments are tests too: no real money is involved.',
            ]],
            ['What isn\'t decided yet?', [
                'Local Goods runs on test money, so some questions have no answer yet. Each needs a lawyer\'s review before real money, and we promise nothing about them until then:',
                '<strong>Whether credits ever expire.</strong> Credits have no expiry date today. The rule for real money isn\'t decided.',
                '<strong>What the law asks about credits nobody uses</strong> (unclaimed-property rules). That includes credits given to someone who left before they ever signed in. Today they stay where they are.',
                '<strong>What happens to credits if an employer or Local Goods closes.</strong>',
            ]],
            ['What do you store about me, and how do I get it deleted?', [
                'The <a href="'.e(route('privacy')).'" class="'.$link.'">Privacy page</a> lists everything we keep, for how long, and how it is deleted. Signed in, <strong>What we store about you</strong> in your account menu shows your own data. To delete your account, email the address on the Privacy page.',
            ]],
            ['What emails will I get?', [
                'Only emails about your own account, payments or work on Local Goods, sent from no-reply@uselocalgoods.com through Amazon SES: invite links, a link to confirm a new account\'s email address, password reset links, replies to messages you sent us, and (which you can turn off on Your account or with the link in the email) decisions on an application to join, changes to the employer terms, and word that a payment that waited for a person has been decided (never which shop, how much or what was decided). We also write to you if you leave an employer or change where you sign in. People who decide payments for a BID or Local Goods also get reminders while payments wait. No newsletters, no tracking, and no link we send contains your email address. Replies reach hello@uselocalgoods.com.',
            ]],
            ['How do I report a security problem?', [
                'Read <a href="'.e(route('security')).'" class="'.$link.'">Security &amp; Trust</a>; it says how to reach us, and our security.txt file lists the contact.',
            ]],
        ]],
    ];
@endphp

@section('content')
    <div class="wrap">
        <header class="page-head">
            <x-station-sign as="p">Questions</x-station-sign>
            <h1 class="page-title">Questions and answers</h1>
            <x-last-updated page="faq" />
            <p class="page-lede">
                Short answers about how Local Goods works today for independent shops and services in a business district. Local Goods is a student prototype in Stripe test mode. Cannot find your question? <a href="{{ route('contact') }}" class="{{ $link }}">Contact us</a>.
            </p>
        </header>

        <div class="max-w-[42rem] space-y-12 pb-12">
            @foreach ($groups as $key => [$title, $items])
                <section aria-labelledby="faq-{{ $key }}" id="{{ $key }}" class="scroll-mt-24">
                    <h2 id="faq-{{ $key }}" class="text-2xl font-extrabold">{{ $title }}</h2>
                    <div class="mt-4 border-t border-line">
                        @foreach ($items as [$question, $paragraphs])
                            <details class="faq-item border-b border-line">
                                <summary class="cursor-pointer py-3.5 font-bold">{{ $question }}</summary>
                                <div class="space-y-3 pb-4 text-muted">
                                    @foreach ($paragraphs as $p)
                                        <p>{!! $p !!}</p>
                                    @endforeach
                                </div>
                            </details>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    </div>
@endsection
