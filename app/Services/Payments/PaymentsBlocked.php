<?php

namespace App\Services\Payments;

use App\Support\StripeMode;
use InvalidArgumentException;

/**
 * Buying credits, or sweeping, while payments are blocked (ADR 0051): the
 * Stripe settings are missing, incomplete or live on a server where nothing
 * may be simulated. Without this, credits would be handed out for free.
 */
class PaymentsBlocked extends InvalidArgumentException
{
    public const MESSAGE = 'Payments aren\'t available right now. Nothing was charged.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    /** Nothing new may be bought or swept. @throws self */
    public static function refuse(): void
    {
        if (StripeMode::blocked()) {
            throw new self;
        }
    }

    /** Credits without a real payment, on a server where nothing may be pretended, whatever its keys. @throws self */
    public static function refuseSimulated(): void
    {
        if (StripeMode::blocked() || ! StripeMode::maySimulate()) {
            throw new self;
        }
    }
}
