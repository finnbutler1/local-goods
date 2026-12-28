<?php

use Tests\Support\OutsideServices;

require __DIR__.'/../vendor/autoload.php';

// Before any test: no real outside service can be reached (ADR 0057).
OutsideServices::block();
