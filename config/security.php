<?php

// Browser security headers (App\Http\Middleware\SecurityHeaders, ADR 0050).
return [

    // The Content-Security-Policy is enforced unless CSP_ENFORCE is exactly
    // false. Kill switch: set CSP_ENFORCE=false in the Beanstalk environment
    // properties (a configuration change, no redeploy) and the same policy is
    // sent report-only, blocking nothing. Remove it (or set true) to enforce
    // again. Beanstalk only: never in a deploy file or seeder
    // (SecurityHeadersTest checks).
    'csp_enforce' => env('CSP_ENFORCE', true) !== false,

    // Inline styles are blocked too (ADR 0057), unless CSP_STRICT_STYLES is
    // exactly false: then they are allowed again and only reported, and
    // everything else stays enforced. The same kind of switch, with the same
    // rules: Beanstalk only, a configuration change, no redeploy.
    'csp_strict_styles' => env('CSP_STRICT_STYLES', true) !== false,
];
