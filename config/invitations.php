<?php

// Invite links (ADR 0047 §4, step 6; Finn's decisions of 2026-12-10).
return [
    // An invite works for this many days.
    'days' => 7,

    // At most this many open (unused, unrevoked, unexpired) invites per organization.
    'max_open' => 200,
];
