<?php

return [
    // Where every "Request a demo" button sends its email. Built in one place
    // by App\Support\DemoRequestLink. Nothing is sent from the server.
    'demo_email' => env('LOCALGOODS_DEMO_EMAIL', 'butlerf@cua.edu'),

    // The Contact page (/contact): the one address it shows, as a small mailto
    // under the form. The form itself stores messages and never sends email.
    'contact_email' => 'hello@uselocalgoods.com',

    // The one "Last updated" date shown on /privacy and /terms. Change it
    // whenever either page changes in substance.
    'policies_updated' => '2026-12-09',

    // `contact:purge` deletes Contact page messages older than this.
    'contact_retention_months' => 12,
];
