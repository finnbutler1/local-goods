<?php

// Employer self sign-up (ADR 0047 §3, step 8).
return [

    // The public form /employers/apply. Off unless EMPLOYER_SIGNUP_ENABLED is
    // exactly true. Set it only in the Beanstalk environment properties, and
    // never in a deploy file or seeder (EmployerSignupFlagTest checks). Off =
    // every /employers/apply page answers 404 and no page links to it. Try it
    // yourself has its own sandbox form, always on inside a sandbox.
    'enabled' => env('EMPLOYER_SIGNUP_ENABLED', false) === true,

    // One IP may send this many applications per 10 minutes.
    'per_ten_minutes' => 3,

    // The version of the employer terms (/terms#employers), as the date they
    // last changed in substance. Changing it makes every employer that must
    // accept the terms (EmployerTerms::required) accept them again before it
    // can buy, give or invite.
    'terms_version' => '2026-12-29',
];
