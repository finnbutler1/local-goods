<?php

/*
 * How long a staff sign-in lasts (ADR 0056): platform admin, BID admin and HR
 * admin accounts, shared demo ones included. Fixed here on purpose, never read
 * from the environment: a setting could quietly switch it off.
 */
return [
    // Signed out after this long without opening a page, typing, clicking or scrolling.
    'idle_minutes' => 30,

    // Signed out this long after signing in, however active.
    'max_hours' => 12,

    // The page warns this long before either.
    'warn_seconds' => 120,
];
