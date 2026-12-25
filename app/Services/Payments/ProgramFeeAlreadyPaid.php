<?php

namespace App\Services\Payments;

use InvalidArgumentException;

/** This program year's BID program fee is already paid: nothing to start, and nothing went wrong. */
class ProgramFeeAlreadyPaid extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('This program year is already paid. Nothing more was charged.');
    }
}
