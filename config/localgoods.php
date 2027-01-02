<?php

return [
    // The brand tagline: footer, sidebar, sign-in page and the meta description.
    // Change it here and nowhere else.
    'tagline' => 'Spend where you work.',
    // On a residential building's signed-in pages, its manager's and its residents' (ADR 0062).
    'tagline_home' => 'Spend where you live.',

    // Where every "Request a demo" button sends its email. Built in one place
    // by App\Support\DemoRequestLink. Nothing is sent from the server.
    'demo_email' => env('LOCALGOODS_DEMO_EMAIL', 'butlerf@cua.edu'),

    // The Contact page (/contact): the one address it shows, as a small mailto
    // under the form. The form itself stores messages and never sends email.
    'contact_email' => 'hello@uselocalgoods.com',

    // The "Last updated" date of every page that shows one
    // (<x-last-updated page="...">), as YYYY-MM-DD.
    // Update the date when you change the meaning of the page, not for typo fixes.
    // The Guide page gets an entry here when it exists.
    // Privacy and Terms have one each. Neither asks employers to accept anything
    // again: that is `employer_signup.terms_version`.
    'pages_updated' => [
        'privacy' => '2027-01-01',
        'terms' => '2026-12-30',
        'security' => '2026-12-28',
        'coming-next' => '2026-12-30',
        'who-does-what' => '2026-12-30',
        'district' => '2026-12-07',
        'projection' => '2026-12-06',
        'business-model' => '2026-12-30',
        'eval' => '2026-12-30',
        'faq' => '2027-01-01',
    ],

    // `contact:purge` deletes Contact page messages older than this.
    'contact_retention_months' => 12,
];
