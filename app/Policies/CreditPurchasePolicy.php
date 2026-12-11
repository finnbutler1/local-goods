<?php

namespace App\Policies;

use App\Models\CreditPurchase;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Auth\Access\Response;

/**
 * A credit purchase belongs to one employer (ADR 0047 §2.4). Another
 * employer's purchase answers 404, not 403, so its existence isn't
 * confirmed, and nothing changes. Judges see the demo employer's only, and
 * their writes stay refused by manage-employer-program and BlockJudgeWrites.
 */
class CreditPurchasePolicy
{
    public function __construct(private CurrentOrganization $current) {}

    public function view(User $user, CreditPurchase $purchase): Response
    {
        return $purchase->employer_id === $this->current->employer($user)?->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function manage(User $user, CreditPurchase $purchase): Response
    {
        return $this->view($user, $purchase);
    }
}
