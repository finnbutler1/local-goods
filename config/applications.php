<?php

// Merchant applications from the public "Apply to join" form (ADR 0031).
// How long applications and address lookups are kept: config/retention.php.
return [

    // One IP may send this many applications per 10 minutes.
    'per_ten_minutes' => 3,
];
