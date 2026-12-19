<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * A Stripe call failed. The message is safe to show and log: it never holds
 * a key. `$definite` is false when we can't tell whether Stripe acted (a
 * timeout, "already in progress", a Stripe error), so a retry must look at
 * what Stripe has first and reuse the same idempotency key (ADR 0048).
 */
class StripeGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $definite = true, public readonly ?string $stripeCode = null)
    {
        parent::__construct($message);
    }
}
