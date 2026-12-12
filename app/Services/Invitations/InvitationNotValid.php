<?php

namespace App\Services\Invitations;

use RuntimeException;

/**
 * Every way an invite link can fail to open or be used (unknown, wrong
 * token, used, revoked, expired, the roster row taken): one plain answer,
 * with no detail (ADR 0047 §4, like PayCodes::NOT_VALID).
 */
class InvitationNotValid extends RuntimeException
{
    public const MESSAGE = "This invite link isn't valid. Ask the person who sent it for a new one.";

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
