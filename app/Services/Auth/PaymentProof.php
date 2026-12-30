<?php

namespace App\Services\Auth;

use App\Models\Employee;
use App\Models\Redemption;
use Illuminate\Support\Collection;

/**
 * Two recent payments, as proof of who someone is (ADR 0061): the shop, the
 * day and the exact amount of each. HR never sees any of these.
 *
 * Nor may the work mailbox answer it. A payment that waited for a person sent
 * "a payment you made on Dec 29 has been decided" there, so those never count;
 * no email ever names a shop or an amount. With fewer than two that count,
 * nothing can be proved and nothing moves.
 */
class PaymentProof
{
    /** Saved on the change: which kind of proof, never the answer. */
    public const KIND = 'two_payments';

    public const NEEDED = 2;

    /** Only the newest ones count, so a lucky guess has few to hit. */
    public const RECENT = 10;

    public function isPossible(Employee $employee): bool
    {
        return $this->payments($employee)->count() >= self::NEEDED;
    }

    /** @param  list<array{shop: int, day: string, cents: int}>  $answers day as Y-m-d, DC time */
    public function matches(Employee $employee, array $answers): bool
    {
        $left = $this->payments($employee)->map(fn (Redemption $p) => self::key($p->merchant_id, $p->created_at->copy()->timezone('America/New_York')->toDateString(), $p->amount_cents))->all();
        if (count($answers) !== self::NEEDED) {
            return false;
        }
        foreach ($answers as $answer) {
            $at = array_search(self::key($answer['shop'], $answer['day'], $answer['cents']), $left, true);
            if ($at === false) {
                return false;
            }
            unset($left[$at]);   // the same payment twice is one payment
        }

        return true;
    }

    /** @return Collection<int, Redemption> cleared by themselves, and never waited: no email was ever sent about them */
    private function payments(Employee $employee): Collection
    {
        return $employee->redemptions()->where('status', Redemption::STATUS_APPROVED)->whereNull('limit_reason')->whereNull('reviewed_at')->doesntHave('decision')
            ->latest()->latest('id')->limit(self::RECENT)->get();
    }

    private static function key(int $shop, string $day, int $cents): string
    {
        return "{$shop}|{$day}|{$cents}";
    }
}
