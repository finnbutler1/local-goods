<?php

namespace App\Services\Forms;

use RuntimeException;

/** This attempt took so long that it was given up on (ADR 0052). Nothing it did was saved. */
class FormAttemptReplaced extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This attempt was replaced by a later one; nothing was saved.');
    }
}
