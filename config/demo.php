<?php

/*
| One demo account per role, created by `php artisan demo:seed-accounts`.
| Names are synthetic. Passwords come only from the environment (.env locally,
| Beanstalk environment properties in production): an account whose password
| is blank is skipped, never given a made-up one.
|
| The judge account is the shared "Public judge access" reviewer linked from
| the README. Reviewers never have a password: it signs in only with the
| magic link the platform admin makes on /admin/reviewers.
*/

return [
    'accounts' => [
        'platform_admin' => [
            'name' => env('PLATFORM_ADMIN_NAME') ?: 'Riley Chen',
            'email' => env('PLATFORM_ADMIN_EMAIL') ?: 'riley.chen@example.com',
            'password' => env('DEMO_PASSWORD_PLATFORM_ADMIN'),
        ],
        'bid_admin' => [
            'name' => 'Sam Taylor',
            'email' => 'sam.taylor@goldentriangle.uselocalgoods.com',
            'password' => env('DEMO_PASSWORD_BID_ADMIN'),
        ],
        'employer_admin' => [
            'name' => 'Alex Morgan',
            'email' => 'alex.morgan@meridianpolicygroup.com',
            'password' => env('DEMO_PASSWORD_EMPLOYER_ADMIN'),
            // The fictional demo employer this login runs (DatabaseSeeder), and the one judges view as.
            'business' => 'Meridian Policy Group',
        ],
        'employee' => [
            'name' => 'Jordan Rivera',
            'email' => 'jordan.rivera@meridianpolicygroup.com',
            'password' => env('DEMO_PASSWORD_EMPLOYEE'),
        ],
        'merchant' => [
            'name' => 'Priya Natarajan',
            'email' => 'priya.natarajan@farragutgrind.com',
            'password' => env('DEMO_PASSWORD_MERCHANT'),
            // The fictional demo merchant this login runs (DatabaseSeeder).
            'business' => 'Farragut Grind',
        ],
        'judge' => [
            'name' => 'Public judge access',
            'email' => 'public.judge@example.com',
        ],
    ],

    /*
    | The address each of these logins had before, by role. demo:update-emails
    | moves them; until it has run, demo:seed-accounts skips the role instead
    | of creating a second login. Platform admin and judge are never in here.
    */
    'previous_emails' => [
        'bid_admin' => 'sam.taylor@example.com',
        'employer_admin' => 'alex.morgan@example.com',
        'employee' => 'jordan.rivera@example.com',
        'merchant' => 'priya.natarajan@example.com',
    ],

    /*
    | The demo accounts' fictional organisations. Someone else could own these
    | domains, so no email is ever sent to them, in any environment
    | (App\Support\DemoMailGuard). Exact domains only: never uselocalgoods.com
    | itself, a real reviewer's domain or anything else. sandbox.invalid (every
    | sandbox login and invite) and retired.invalid (retired judges) can never
    | receive mail; they are listed so nothing even tries (ADR 0047 step 10).
    | So are the reserved example domains (RFC 2606): old demo addresses, the
    | platform admin's fallback and the public judge use them, and a send there
    | would only bounce and count against Local Goods with Amazon SES.
    */
    'mail_blocked_domains' => [
        'meridianpolicygroup.com',
        'farragutgrind.com',
        'goldentriangle.uselocalgoods.com',
        'sandbox.invalid',
        'retired.invalid',
        'example.com',
        'example.org',
        'example.net',
        'example.test',
    ],

    /*
    | Reset demo (DemoResetter) erases every live demo example, so it only
    | ever runs on a laptop or in tests. Deliberately no env override: nothing
    | set on Beanstalk can turn it on. The reset-demo gate also refuses in
    | production on its own.
    */
    'reset_enabled' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true),

    /*
    | The most the shared demo employer login (App\Support\DemoLogins) may buy
    | in one purchase, in cents. Every other employer admin keeps the normal
    | form limit. Validation only: no money rule changes.
    */
    'employer_purchase_cap_cents' => 500_000,

    /*
    | The most the shared demo BID admin login may pay for the BID annual
    | program fee (ADR 0044), in cents: the Large tier. Payment is in Stripe
    | test mode only, and once a program year is paid nobody can pay it again.
    */
    'bid_program_fee_cap_cents' => 500_000,
];
