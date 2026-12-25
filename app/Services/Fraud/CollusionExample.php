<?php

namespace App\Services\Fraud;

use App\Models\District;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\RedemptionService;
use App\Support\CurrentOrganization;
use Closure;
use Database\Seeders\DemoHistorySeeder;
use InvalidArgumentException;

/**
 * "Run a collusion example" on the fraud review page (ADR 0016, admins only).
 * Makes one fresh redemption with the credit-to-cash shape at Farragut
 * Grind: a round amount using most of a synthetic employee's balance, far
 * above a café's usual ticket. It goes through the normal redemption path,
 * so the real Redemption Fraud Detection check scores it and the real
 * TransferGate decides about money. Whatever the AI answers is what the page
 * shows: if it clears, that is an honest miss.
 *
 * Only the seeded synthetic employees (DemoHistorySeeder::NAMES), never
 * Jordan Rivera, whose history other demos depend on. No people, credits or
 * allocations are created: it spends a balance the seed already gave.
 *
 * Demo world only (ADR 0047 step 3): it runs in a demo district, at that
 * district's demo merchant, with synthetic employees of a demo employer in
 * it; anything else is refused before a row changes.
 */
class CollusionExample
{
    /** The smallest example: $20 is where "round number" starts. */
    public const MIN_CENTS = 2000;

    public const NOT_DEMO = 'The collusion example runs only in the demo world. Nothing was changed.';

    public function __construct(private RedemptionService $redemptions) {}

    /**
     * Offered only in the demo district, which holds the demo merchant and its
     * seeded history: not in the sandbox's second demo district (ADR 0047 step 4).
     */
    public static function availableIn(District $district): bool
    {
        return $district->is_demo && $district->is(CurrentOrganization::demoDistrict());
    }

    /** @param  ?Closure(Redemption): void  $whenRecorded  runs last, inside the transaction that saves it (ADR 0052) */
    public function run(District $district, ?Closure $whenRecorded = null): Redemption
    {
        if (! $district->is_demo) {
            throw new InvalidArgumentException(self::NOT_DEMO);
        }

        $merchant = Merchant::where('is_demo', true)->inDistrict($district)->where('name', config('demo.accounts.merchant.business'))->first()
            ?? throw new InvalidArgumentException('The demo merchant is missing. Press Reset demo first.');

        $step = (int) config('fraud.round_number_step_cents');

        $employee = Employee::whereIn('display_name', DemoHistorySeeder::NAMES)
            ->whereHas('employer', fn ($q) => $q->where('is_demo', true)->where('district_id', $district->id))
            ->orderBy('id')->get()
            ->map(fn (Employee $e) => [$e, $e->balanceCents()])
            ->filter(fn (array $pair) => $pair[1] >= self::MIN_CENTS)
            ->sortByDesc(fn (array $pair) => $pair[1])
            ->first();

        if ($employee === null) {
            throw new InvalidArgumentException('No synthetic employee has '.(self::MIN_CENTS / 100).' dollars left for an example. Press Reset demo first.');
        }

        [$employee, $balance] = $employee;

        return $this->redemptions->redeem($employee, $merchant, intdiv($balance, $step) * $step, whenRecorded: $whenRecorded);
    }
}
