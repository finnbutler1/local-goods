<?php

namespace App\Services\Reports;

use App\Models\CreditLedgerEntry as E;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\StripeMovement;
use App\Services\Solvency\LedgerTranches;
use App\Services\Solvency\SolvencyCheck;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One set of numbers (ADR 0060): the name, plain meaning and ledger query of
 * every figure about credits and spending. Pages, CSVs and reports read them
 * here and nowhere else, so the same word is always the same number.
 *
 * Each figure counts on the date of its ledger line, in Washington, DC time:
 * spending when the payment clears, a refund when it completes. So a decision
 * made today never changes a month that is over.
 *
 * Everything in credits() adds up, at any moment (BOUGHT_SUM), and so does
 * everything in payouts() (SPENT_SUM). Read-only: writes nothing, asks
 * Stripe nothing.
 */
final class Measures
{
    public const BOUGHT = 'bought';

    public const GIVEN = 'given';

    public const SPENT = 'spent';

    public const WAITING = 'waiting';

    public const WITH_EMPLOYEES = 'with_employees';

    public const NOT_GIVEN = 'not_given';

    public const REFUNDED = 'refunded_to_employer';

    public const REFUND_ON_ITS_WAY = 'refund_on_its_way';

    public const SHORT_OPEN = 'shortfall_open';

    public const SHORT_COLLECTED = 'shortfall_collected';

    public const SHORT_COVERED = 'shortfall_covered';

    public const PAID_TO_SHOPS = 'paid_to_shops';

    public const OWED_TO_SHOPS = 'owed_to_shops';

    public const SHOP_FEE = 'shop_fee';

    /** key => [name, what it means] */
    public const MEANING = [
        self::BOUGHT => ['Credits bought', 'Credits an employer has paid for. A purchase nobody has paid yet, and any fee, are not in it.'],
        self::GIVEN => ['Given to employees', 'Credits put in employees\' wallets.'],
        self::SPENT => ['Spent', 'Payments that cleared, less what shops refunded. Includes any sales tax the shop charged. Counted on the day the payment cleared.'],
        self::WAITING => ['Waiting for a person', 'Payments set aside until a person decides. Not spent, and not owed to the shop yet.'],
        self::WITH_EMPLOYEES => ['Still with employees', 'Credits in employees\' wallets, not spent yet.'],
        self::NOT_GIVEN => ['Not given out', 'Credits the employer still holds, including any that came back from a payment that was not approved. The employer reads of that part later, with its next spending update.'],
        self::REFUNDED => ['Refunded to the employer', 'Money for credits that went back to the employer\'s card, by a refund or because the bank took it back in a dispute.'],
        self::REFUND_ON_ITS_WAY => ['Refund to the employer on its way', 'Credits set aside for a refund to the employer that has not finished.'],
        self::SHORT_OPEN => ['Still missing', 'Money that went back to the employer\'s card for credits already given out, and that nobody has made up yet.'],
        self::SHORT_COLLECTED => ['Made up by the employer', 'Missing money that was taken from the employer\'s unspent credits later. Already counted in what was refunded.'],
        self::SHORT_COVERED => ['Covered by Local Goods', 'Missing money that Local Goods paid itself.'],
        self::PAID_TO_SHOPS => ['Paid to shops', 'Payouts, less any money pulled back.'],
        self::OWED_TO_SHOPS => ['Owed to shops', 'Cleared sales, less refunds, that have not been paid out yet.'],
        self::SHOP_FEE => ['Shop fee', 'The Local Goods fee taken from sales.'],
    ];

    /** Sum 1: what was bought, and what was made up for it, is somewhere. Left side, right side. */
    public const BOUGHT_SUM = [
        [self::BOUGHT, self::SHORT_OPEN, self::SHORT_COVERED],
        [self::SPENT, self::WAITING, self::WITH_EMPLOYEES, self::NOT_GIVEN, self::REFUNDED, self::REFUND_ON_ITS_WAY],
    ];

    /** Sum 2: what was spent has been paid to the shops or is owed to them. */
    public const SPENT_SUM = [[self::SPENT], [self::PAID_TO_SHOPS, self::OWED_TO_SHOPS, self::SHOP_FEE]];

    private function __construct(private ?int $employerId = null, private ?int $merchantId = null, private ?int $districtId = null, private bool $demoOnly = false, private ?int $personId = null) {}

    public static function employer(Employer|int $employer): self
    {
        return new self(employerId: $employer instanceof Employer ? $employer->id : $employer);
    }

    public static function shop(Merchant|int $merchant): self
    {
        return new self(merchantId: $merchant instanceof Merchant ? $merchant->id : $merchant);
    }

    /** One person's own payments, for spending() only. Never for anyone but them: App\Services\Buildings\ResidentMonth. */
    public static function ownSpending(Employee $person): self
    {
        return new self(employerId: $person->employer_id, personId: $person->id);
    }

    /** One district's shops and employers, or every district's. */
    public static function district(?District $district = null): self
    {
        return new self(districtId: $district?->id);
    }

    /** Every demo district's: what the public pages show. */
    public static function demoWorld(): self
    {
        return new self(demoOnly: true);
    }

    public static function label(string $figure): string
    {
        return self::MEANING[$figure][0];
    }

    public static function meaning(string $figure): string
    {
        return self::MEANING[$figure][1];
    }

    /**
     * Where the credits are, at $before (now if not given): every line up to
     * then. For one employer, a district or everything; never for one shop.
     *
     * @return array<string, int> cents
     */
    public function credits(?CarbonInterface $before = null): array
    {
        $employer = $this->byType($this->employerLines($before));
        $employee = $this->byType($this->employeeLines($before));
        $sum = fn (Collection $lines, string ...$types) => (int) collect($types)->sum(fn ($t) => $lines[$t] ?? 0);

        // Held: a payment's own line, with no line yet that ends the wait.
        $ended = $this->spendingLines($before)->whereIn('e.type', LedgerTranches::RESOLVES_HELD)->distinct()->select('e.redemption_id');
        $waiting = -(int) $this->employeeLines($before)->where('e.type', LedgerTranches::HOLDS_REDEMPTION)->whereNotIn('e.redemption_id', $ended)->sum('e.amount_cents');

        // A refund the app made: its line is amount 0, the amount is on its action.
        $lineAmounts = app(SolvencyCheck::class)->refundLineAmounts();
        $byApp = (int) $this->employerLines($before)->whereIn('e.type', [E::TYPE_EMPLOYER_REFUNDED, E::TYPE_EMPLOYER_REFUND_RETURNED])->pluck('e.id')->sum(fn ($id) => $lineAmounts[$id]['amount'] ?? 0);

        // Money Stripe took back without the app, less the part that was a fee, and what of it the credits could not pay.
        $platform = $this->byType($this->purchaseLines($before)->where('e.platform', true));
        $moved = -(int) DB::table('stripe_movements as m')->whereIn('m.type', StripeMovement::PAYMENT_TYPES)->whereIn('m.id', $this->purchaseLines($before)->whereNotNull('e.stripe_movement_id')->select('e.stripe_movement_id'))->sum('m.amount_cents');
        $fees = -$sum($platform, E::TYPE_STRIPE_FEES_TAKEN, E::TYPE_STRIPE_FEES_RETURNED);
        $covered = -$sum($platform, E::TYPE_SHORTFALL_COVERED, E::TYPE_SHORTFALL_COVER_REPAID);
        $taken = -$sum($employer, E::TYPE_STRIPE_CREDITS_TAKEN, E::TYPE_STRIPE_CREDITS_RETURNED, E::TYPE_SHORTFALL_COLLECTED);

        return [
            self::BOUGHT => $sum($employer, E::TYPE_PURCHASE),
            self::GIVEN => $sum($employee, E::TYPE_ALLOWANCE),
            self::SPENT => $this->spentCents(before: $before),
            self::WAITING => $waiting,
            self::WITH_EMPLOYEES => (int) $employee->sum(),
            self::NOT_GIVEN => (int) $employer->sum(),
            self::REFUNDED => $byApp + $moved - $fees,
            self::REFUND_ON_ITS_WAY => -$sum($employer, E::TYPE_EMPLOYER_REFUND_HOLD, E::TYPE_EMPLOYER_REFUND_RELEASED) - $byApp,
            self::SHORT_OPEN => $moved - $fees - $taken - $covered,
            self::SHORT_COLLECTED => -$sum($employer, E::TYPE_SHORTFALL_COLLECTED),
            self::SHORT_COVERED => $covered,
        ];
    }

    /**
     * Where the money for what was spent is, at $before.
     *
     * @return array<string, int> cents
     */
    public function payouts(?CarbonInterface $before = null): array
    {
        $lines = $this->byType($this->merchantLines($before));
        $sum = fn (string ...$types) => (int) collect($types)->sum(fn ($t) => $lines[$t] ?? 0);

        return [
            self::SPENT => $sum(E::TYPE_MERCHANT_EARNED, E::TYPE_MERCHANT_REFUNDED),
            self::PAID_TO_SHOPS => -$sum(E::TYPE_PAYOUT, E::TYPE_PAYOUT_REVERSED, E::TYPE_REFUND_REVERSAL),
            self::OWED_TO_SHOPS => (int) $lines->sum(),
            self::SHOP_FEE => -$sum(E::TYPE_MERCHANT_FEE, E::TYPE_MERCHANT_FEE_RETURNED),
        ];
    }

    /** Cleared payments less shop refunds, from $from (included) to $before (not included). */
    public function spentCents(?CarbonInterface $from = null, ?CarbonInterface $before = null): int
    {
        return (int) $this->spendingLines($before, $from)->whereIn('e.type', [E::TYPE_MERCHANT_EARNED, E::TYPE_MERCHANT_REFUNDED])->sum('e.amount_cents');
    }

    /** What shops gave back to employees, as a positive number. */
    public function refundedByShopsCents(?CarbonInterface $from = null, ?CarbonInterface $before = null): int
    {
        return -(int) $this->spendingLines($before, $from)->where('e.type', E::TYPE_MERCHANT_REFUNDED)->sum('e.amount_cents');
    }

    /** Every payment waiting for a person at $before (now if not given), however old. @return array{count: int, cents: int} */
    public function waiting(?CarbonInterface $before = null): array
    {
        $ended = $this->spendingLines($before)->whereIn('e.type', LedgerTranches::RESOLVES_HELD)->distinct()->select('e.redemption_id');
        $row = $this->spendingLines($before)->where('e.type', LedgerTranches::HOLDS_REDEMPTION)->whereNotIn('e.redemption_id', $ended)
            ->selectRaw('COUNT(*) as payments, COALESCE(SUM(e.amount_cents), 0) as cents')->first();

        return ['count' => (int) $row->payments, 'cents' => -(int) $row->cents];
    }

    /** Employees who had credits to spend in the period: some left when it began, or given to them during it. */
    public function couldSpend(CarbonInterface $from, CarbonInterface $before): int
    {
        $left = $this->employeeLines($from)->groupBy('e.employee_id')->havingRaw('SUM(e.amount_cents) > 0')->pluck('e.employee_id');
        $given = $this->employeeLines($before)->where('e.created_at', '>=', $from->copy()->utc())->where('e.type', E::TYPE_ALLOWANCE)->distinct()->pluck('e.employee_id');

        return $left->merge($given)->unique()->count();
    }

    /**
     * Since launch, or up to $before. A payment and its people still count after a refund.
     *
     * @return array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int}
     */
    public function totals(?CarbonInterface $before = null): array
    {
        $paid = "CASE WHEN e.type = '".E::TYPE_MERCHANT_EARNED."' THEN";
        $row = $this->spendingLines($before)->whereIn('e.type', [E::TYPE_MERCHANT_EARNED, E::TYPE_MERCHANT_REFUNDED])->selectRaw(
            "COALESCE(SUM(e.amount_cents), 0) AS spent_cents, COUNT({$paid} 1 END) AS visits, COUNT(DISTINCT {$paid} r.merchant_id END) AS merchants, "
            ."COUNT(DISTINCT {$paid} r.employee_id END) AS employees, COUNT(DISTINCT {$paid} person.employer_id END) AS employers")->first();

        return array_map(intval(...), (array) $row);
    }

    /**
     * Every cleared payment and shop refund in the period, oldest first:
     * cents is negative for a refund. For totals, trends and counts; never
     * shown one by one to anyone but the shop.
     *
     * @return Collection<int, object{line_id: int, cents: int, refund: bool, redemption_id: int, employee_id: int, employer_id: int, merchant_id: int, category: string, at: Carbon}>
     */
    public function spending(?CarbonInterface $from = null, ?CarbonInterface $before = null): Collection
    {
        return $this->spendingLines($before, $from)->whereIn('e.type', [E::TYPE_MERCHANT_EARNED, E::TYPE_MERCHANT_REFUNDED])
            ->join('merchants as shop', 'shop.id', '=', 'r.merchant_id')->orderBy('e.created_at')->orderBy('e.id')
            ->get(['e.id', 'e.amount_cents', 'e.type', 'e.redemption_id', 'e.created_at', 'r.employee_id', 'r.merchant_id', 'person.employer_id', 'shop.category'])
            ->map(fn ($row) => (object) [
                'line_id' => (int) $row->id, 'cents' => (int) $row->amount_cents, 'refund' => $row->type === E::TYPE_MERCHANT_REFUNDED, 'redemption_id' => (int) $row->redemption_id,
                'employee_id' => (int) $row->employee_id, 'employer_id' => (int) $row->employer_id, 'merchant_id' => (int) $row->merchant_id,
                'category' => $row->category, 'at' => Carbon::parse($row->created_at, 'UTC'),
            ]);
    }

    /** @return Collection<string, int> type => cents */
    private function byType(Builder $lines): Collection
    {
        return $lines->groupBy('e.type')->selectRaw('e.type, SUM(e.amount_cents) as total')->pluck('total', 'type')->map(fn ($v) => (int) $v);
    }

    private function lines(?CarbonInterface $before, ?CarbonInterface $from = null): Builder
    {
        return DB::table('credit_ledger_entries as e')
            ->when($from, fn ($q) => $q->where('e.created_at', '>=', $from->copy()->utc()))
            ->when($before, fn ($q) => $q->where('e.created_at', '<', $before->copy()->utc()));
    }

    /** The employers this counts, or null for every one. */
    private function employers(): ?Builder
    {
        return match (true) {
            $this->employerId !== null => DB::table('employers')->where('id', $this->employerId)->select('id'),
            $this->districtId !== null => DB::table('employers')->where('district_id', $this->districtId)->select('id'),
            $this->demoOnly => DB::table('employers')->where('is_demo', true)->select('id'),
            default => null,
        };
    }

    private function employerLines(?CarbonInterface $before): Builder
    {
        return $this->lines($before)->whereNotNull('e.employer_id')->when($this->employers(), fn ($q, $ids) => $q->whereIn('e.employer_id', $ids));
    }

    private function employeeLines(?CarbonInterface $before): Builder
    {
        return $this->lines($before)->whereNotNull('e.employee_id')
            ->when($this->employers(), fn ($q, $ids) => $q->whereIn('e.employee_id', DB::table('employees')->whereIn('employer_id', $ids)->select('id')));
    }

    /** Lines about a credit purchase, on any account. */
    private function purchaseLines(?CarbonInterface $before): Builder
    {
        return $this->lines($before)->whereNotNull('e.credit_purchase_id')
            ->when($this->employers(), fn ($q, $ids) => $q->whereIn('e.credit_purchase_id', DB::table('credit_purchases')->whereIn('employer_id', $ids)->select('id')));
    }

    /** Lines on the shops' own accounts. */
    private function merchantLines(?CarbonInterface $before): Builder
    {
        return $this->lines($before)->whereNotNull('e.merchant_id')
            ->when($this->merchantId !== null, fn ($q) => $q->where('e.merchant_id', $this->merchantId))
            ->when($this->districtId !== null, fn ($q) => $q->whereIn('e.merchant_id', DB::table('merchants')->where('district_id', $this->districtId)->select('id')))
            ->when($this->demoOnly, fn ($q) => $q->whereIn('e.merchant_id', DB::table('merchants')->where('is_demo', true)->select('id')));
    }

    /** Lines about a payment: by this employer's people, or at this shop, or at this district's shops. */
    private function spendingLines(?CarbonInterface $before, ?CarbonInterface $from = null): Builder
    {
        return $this->lines($before, $from)->join('redemptions as r', 'r.id', '=', 'e.redemption_id')->join('employees as person', 'person.id', '=', 'r.employee_id')
            ->when($this->employerId !== null, fn ($q) => $q->where('person.employer_id', $this->employerId))
            ->when($this->personId !== null, fn ($q) => $q->where('person.id', $this->personId))
            ->when($this->merchantId !== null, fn ($q) => $q->where('r.merchant_id', $this->merchantId))
            ->when($this->districtId !== null, fn ($q) => $q->whereIn('r.merchant_id', DB::table('merchants')->where('district_id', $this->districtId)->select('id')))
            ->when($this->demoOnly, fn ($q) => $q->whereIn('r.merchant_id', DB::table('merchants')->where('is_demo', true)->select('id')));
    }
}
