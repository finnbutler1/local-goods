<?php

namespace App\Http\Controllers\Employer;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Enums\Role;
use App\Exceptions\EmployeeCantReceive;
use App\Exceptions\EmployeeOptedOut;
use App\Http\Controllers\Controller;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\CreditLedger;
use App\Services\EmployerMetrics;
use App\Services\EmployerProgram;
use App\Services\Employers\EmployerTerms;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Payments\PaymentsBlocked;
use App\Services\Payments\StripeCheckout;
use App\Services\Payments\StripeGatewayException;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxCheckout;
use App\Services\Sandbox\SandboxCheckoutUnavailable;
use App\Services\Sandbox\SandboxMerchant;
use App\Services\Sandbox\SandboxStripe;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\EmployerPlatformFee;
use App\Support\Money;
use App\Support\ParticipatingEmployees;
use App\Support\PurchaseStory;
use App\Support\ShowMore;
use App\Support\StripeMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The employer/HR dashboard: program setup, buying credits in one step
 * (Stripe's embedded Checkout on this page in test mode, the credits locked
 * until Stripe's webhook confirms; or paid at once, simulated, when Stripe
 * keys are missing; ADR 0015), handing them to
 * employees, and how much the team got out into the neighborhood. The MVP
 * has one employer (ADR 0002). Judges see it read-only; employees are shown
 * by initials and staff number, never by name (ADR 0014).
 */
class EmployerDashboardController extends Controller
{
    /** Dollars with up to two decimals, like the wallet's amount field. */
    public const DOLLARS = 'regex:/^\d{1,6}(\.\d{1,2})?$/';

    /** The HR admin's own employer (their membership), or the demo employer for a judge (ADR 0047). */
    private function employer(): ?Employer
    {
        return app(CurrentOrganization::class)->employer();
    }

    public function show(Request $request, EmployerMetrics $metrics): View
    {
        $employer = $this->employer();

        if ($employer === null) {
            return view('dashboards.employer', ['employer' => null]);
        }

        // People who left can't be given credits (ADR 0061): People lists them.
        $employees = $employer->employees()->whereNull('left_at')->orderBy('id')
            // What they were given this month, never a balance: given less balance is what one person spent (ADR 0060).
            ->withSum(['creditAllocations as given_cents' => fn ($q) => $q->where('allocated_at', '>=', EmployerProgram::month(now())[0])], 'amount_cents')
            ->get();

        // A sandbox: the employee the visitor plays comes first and is labelled as such.
        $playerId = null;
        if (Sandbox::active()) {
            $playerId = app(SandboxMerchant::class)->employee()?->id;
            $employees = $employees->sortBy(fn ($e) => $e->id === $playerId ? 0 : 1)->values();
        }

        $this->checkoutMessage($request, $employer);

        return view('dashboards.employer', [
            'sandboxPlayerId' => $playerId,
            'employer' => $employer,
            'stripe' => StripeMode::active(),
            'paymentsBlocked' => StripeMode::blocked(),
            // Stripe.js's key for the card form: the live one on the live site, the
            // sandbox account's inside a sandbox (where the live one is blank). Never both.
            'checkoutKey' => StripeMode::active() ? (string) config('services.stripe.key') : SandboxStripe::publishableKey(),
            'buy' => $this->buyState($request, $employer),
            // "Buy the missing $X" (ADR 0061) only fills in the form.
            'buyAmount' => is_string($amount = $request->query('buy')) && preg_match(substr(self::DOLLARS, 6), $amount) === 1 ? $amount : null,
            'metrics' => $metrics->for($employer),
            'balance' => $employer->balanceCents(),
            'pendingCents' => EmployerProgram::pendingCents($employer),
            'allocatedThisMonth' => EmployerProgram::allocatedInMonthCents($employer),
            'remainingBudget' => EmployerProgram::remainingBudgetCents($employer),
            'purchases' => $employer->creditPurchases()->with(['demoActivity', 'stripeChanges.movements'])->latest('purchased_at')->latest('id')->when(! $request->boolean('all_purchases'), fn ($q) => $q->take(ShowMore::CAP))->get(),
            'purchasesCount' => $employer->creditPurchases()->count(),
            'showAllPurchases' => $request->boolean('all_purchases'),
            'returned' => self::returnedCredit($employer, $request->boolean('all_purchases') ? PHP_INT_MAX : ShowMore::CAP),
            'allocationGroups' => $groups = self::recentAllocationGroups($employer, $request->boolean('all_given') ? PHP_INT_MAX : ShowMore::CAP),
            'allocationGroupsTotal' => self::allocationGroupTotal($employer, $groups),
            'showAllGiven' => $request->boolean('all_given'),
            'employees' => $employees,
            // Roster rows whose login had its access removed: they couldn't reach a gift, so it is refused (ADR 0061).
            'noAccess' => self::withoutAccess($employer, $employees),
            'refundCorrection' => $employer->latestCorrection,
            'employerFee' => self::employerFeeState($employer),
            // Money for a card payment went back and couldn't all be taken from unspent credits (ADR 0051).
            'givingPaused' => PurchaseStory::paused($employer),
            'termsPending' => EmployerTerms::pending($employer),
            'termsRequired' => EmployerTerms::required($employer),
            'termsLatest' => EmployerTerms::latest($employer),
        ]);
    }

    /**
     * Ids of $employees that have a login but no active employee membership
     * here any more (an HR admin removed it), as Employee::isCutOff says one by one.
     *
     * @return array<int, true>
     */
    private static function withoutAccess(Employer $employer, $employees): array
    {
        $linked = $employees->whereNotNull('user_id');
        if ($linked->isEmpty()) {
            return [];
        }
        $active = OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
            ->where('organization_id', $employer->id)->where('role', Role::Employee->value)->active()
            ->whereIn('user_id', $linked->pluck('user_id'))->pluck('user_id')->flip();

        return $linked->reject(fn ($e) => $active->has($e->user_id))->mapWithKeys(fn ($e) => [$e->id => true])->all();
    }

    /**
     * Back from Stripe's embedded Checkout (?checkout=returned&purchase=…):
     * once Stripe's signed webhook has marked it paid, the green toast says
     * so. Until then the Buy credits card shows "Confirming with Stripe…"
     * and checks by itself (buyState), so there is no toast yet.
     */
    private function checkoutMessage(Request $request, Employer $employer): void
    {
        $purchase = $request->query('checkout') === 'returned' ? $this->purchaseFromQuery($employer, 'purchase') : null;

        if ($purchase?->isStripe()) {
            $request->session()->now('status', Money::format($purchase->amount_cents)." in credits added (Stripe test mode, {$purchase->reference}".self::feeClause($purchase, 'charged').'). Ready to give.');
        }

        // Left Stripe's hosted page without paying (a sandbox's cancel_url, ADR 0045 addendum).
        $left = Sandbox::active() && $request->query('checkout') === 'left' ? $this->purchaseFromQuery($employer, 'purchase') : null;
        if ($left?->isPending()) {
            $request->session()->now('notice', "Payment not finished. Nothing was charged for {$left->reference}; it is waiting under Purchases. Press Continue paying to go back to Stripe, or Cancel.");
        }
    }

    /**
     * What the Buy credits card shows: "paying" (Stripe's card form for this
     * purchase), "confirming" (paid at Stripe, waiting for the webhook),
     * "cancelled" (the form again, filled in, with Try again) or the plain
     * form. Paying is only for someone who may buy; judges see the form.
     *
     * @return array{state: string, purchase: ?CreditPurchase}
     */
    private function buyState(Request $request, Employer $employer): array
    {
        // Live Stripe, or a sandbox with its own account's embedded card form (ADR 0045 addendum).
        $paying = (StripeMode::active() || SandboxStripe::embeddedAvailable()) && Gate::allows('manage-employer-program') ? $this->purchaseFromQuery($employer, 'pay') : null;
        $returned = $request->query('checkout') === 'returned' ? $this->purchaseFromQuery($employer, 'purchase') : null;
        $cancelled = $this->purchaseFromQuery($employer, 'cancelled');

        return match (true) {
            (bool) $paying?->isPending() => ['state' => 'paying', 'purchase' => $paying],
            (bool) $returned?->isPending() => ['state' => 'confirming', 'purchase' => $returned],
            (bool) $cancelled?->isCancelled() => ['state' => 'cancelled', 'purchase' => $cancelled],
            default => ['state' => 'form', 'purchase' => null],
        };
    }

    /**
     * What the Buy credits card says about the employer platform fee (ADR
     * 0042). On: whether the next purchase adds this month's fee, and how
     * much (the same rule as CreditLedger::requestPurchase, read without a
     * lock, so display only). Off: the planned fee as a projection.
     *
     * @return array{on: bool, month: string, employees: int, unit_cents: int, cents: int, adds: bool}
     */
    public static function employerFeeState(Employer $employer): array
    {
        $now = now();
        $month = EmployerPlatformFee::monthOf($now);
        $employees = ParticipatingEmployees::lastMonth($employer, $now);
        $unit = EmployerPlatformFee::unitCents();
        $on = EmployerPlatformFee::charges();
        $taken = CreditPurchase::where('employer_fee_key', EmployerPlatformFee::key($employer, $month))->exists();

        return [
            'on' => $on,
            'month' => $month,
            'employees' => $employees,
            'unit_cents' => $unit,
            'cents' => $employees * $unit,
            'adds' => $on && ! $taken && $employees > 0,
        ];
    }

    private function purchaseFromQuery(Employer $employer, string $key): ?CreditPurchase
    {
        $reference = request()->query($key);

        return is_string($reference) && $reference !== ''
            ? $employer->creditPurchases()->where('reference', $reference)->first()
            : null;
    }

    /**
     * "; $102.50 charged, including a $2.50 platform fee", or nothing when the
     * purchase has no fee (ADR 0021). The employer platform fee (ADR 0042)
     * is named as such, with its month.
     */
    public static function feeClause(CreditPurchase $purchase, string $verb): string
    {
        if ($purchase->hasEmployerFee()) {
            return '; '.Money::format($purchase->totalCents()).' '.$verb.', including a '.Money::format($purchase->employer_fee_cents)
                .' platform fee for '.EmployerPlatformFee::monthLabel($purchase->employer_fee_month);
        }

        return $purchase->platform_fee_cents > 0
            ? '; '.Money::format($purchase->totalCents()).' '.$verb.', including a '.Money::format($purchase->platform_fee_cents).' platform fee'
            : '';
    }

    /**
     * Credit that came back to the employer because a BID admin denied a held
     * redemption as suspected abuse (ADR 0016): the total, how many, and the
     * newest entries for the credits activity. Already part of "Ready to
     * give", since the balance is the sum of the employer's ledger entries.
     *
     * @return array{cents: int, count: int, entries: Collection<int, CreditLedgerEntry>}
     */
    public static function returnedCredit(Employer $employer, int $recent = 8): array
    {
        $query = fn () => $employer->ledgerEntries()->where('type', CreditLedgerEntry::TYPE_REVIEW_DENIED_TO_EMPLOYER);

        return [
            'cents' => (int) $query()->sum('amount_cents'),
            'count' => $query()->count(),
            'entries' => $query()->with('redemption.demoActivity')->latest('created_at')->latest('id')->take($recent)->get(),
        ];
    }

    /**
     * "Recently given", newest first. One bulk action gives everyone the same
     * occasion and amount at the same moment, so allocations sharing all
     * three are shown as one row that expands to the people in it.
     *
     * @return Collection<int, array{occasion: Occasion, amount_cents: int, at: Carbon, allocations: Collection<int, CreditAllocation>}>
     */
    public static function recentAllocationGroups(Employer $employer, int $groups = 8): Collection
    {
        return $employer->creditAllocations()->with('employee')
            ->latest('allocated_at')->latest('id')->when($groups !== PHP_INT_MAX, fn ($q) => $q->take(500))->get()
            ->groupBy(fn (CreditAllocation $a) => $a->allocated_at->toIso8601String().'|'.($a->occasion ?? Occasion::Monthly)->value.'|'.$a->amount_cents)
            ->take($groups)
            ->map(fn (Collection $group) => [
                'occasion' => $group->first()->occasion ?? Occasion::Monthly,
                'amount_cents' => $group->first()->amount_cents,
                'at' => $group->first()->allocated_at,
                'allocations' => $group->sortBy('employee_id')->values(),
            ])->values();
    }

    /**
     * How many "Recently given" rows exist in all, for "Show all N". Only
     * looks at every allocation when the page's list may have been cut short
     * (the page carries at most ShowMore::CAP rows, built from the newest 500
     * allocations).
     *
     * @param  Collection<int, mixed>  $loaded
     */
    private static function allocationGroupTotal(Employer $employer, Collection $loaded): int
    {
        if ($loaded->count() < ShowMore::CAP && $employer->creditAllocations()->count() <= 500) {
            return $loaded->count();
        }

        return self::recentAllocationGroups($employer, PHP_INT_MAX)->count();
    }

    public function updateProgram(Request $request): RedirectResponse
    {
        Gate::authorize('manage-employer-program');
        $employer = $this->employer() ?? abort(404);

        $rules = [
            'monthly_budget' => ['nullable', self::DOLLARS],
            'monthly_allowance' => ['required', self::DOLLARS, 'not_regex:/^0+(\.0+)?$/'],
        ];
        foreach (Occasion::optional() as $occasion) {
            $rules["occasions.{$occasion->value}.enabled"] = ['nullable', 'boolean'];
            $rules["occasions.{$occasion->value}.amount"] = ["required_if_accepted:occasions.{$occasion->value}.enabled", 'nullable', self::DOLLARS];
        }

        $data = $request->validate($rules, $this->messages() + [
            'occasions.*.amount.required_if_accepted' => 'Enter an amount, or switch this occasion off.',
        ]);

        $update = [
            'monthly_budget_cents' => filled($data['monthly_budget'] ?? null) ? Money::toCents($data['monthly_budget']) : null,
            'monthly_allowance_cents' => Money::toCents($data['monthly_allowance']),
        ];
        foreach (Occasion::optional() as $occasion) {
            $on = (bool) ($data['occasions'][$occasion->value]['enabled'] ?? false);
            $update[$occasion->column()] = $on ? Money::toCents($data['occasions'][$occasion->value]['amount']) : null;
        }

        // The employer terms gate (ADR 0047 step 8): until they are accepted, the program can be lowered or
        // paused but not raised or started. A change that raises anything is refused whole, so nothing is half-saved.
        if (EmployerTerms::pending($employer) && EmployerTerms::raises($employer, $update)) {
            return redirect()->to(route('employer.dashboard').'#terms')->with('error', EmployerTerms::message($employer));
        }

        DB::transaction(function () use ($request, $employer, $update) {
            $before = $employer->only(array_keys($update));
            $employer->update($update);
            if (($changed = $employer->getChanges()) !== []) {
                AuditLog::record(AuditAction::EmployerProgramChanged, $request->user(), $employer, [
                    'monthly_budget_cents' => $update['monthly_budget_cents'], 'previous_monthly_budget_cents' => $before['monthly_budget_cents'],
                    'monthly_allowance_cents' => $update['monthly_allowance_cents'], 'previous_monthly_allowance_cents' => $before['monthly_allowance_cents'],
                    'occasions_changed' => array_intersect(array_map(fn (Occasion $o) => $o->column(), Occasion::optional()), array_keys($changed)) !== [],
                ]);
            }
        });

        return redirect()->to(route('employer.dashboard').'#program')->with('status',
            'Program saved. These amounts now fill in the Give credits form, and the monthly budget is checked on every gift from now on. Credits already given don\'t change.');
    }

    /**
     * "Buy credits", one step. Stripe test mode: the pending purchase is
     * written and the page comes back with Stripe's card form for it; the
     * credits unlock only when the webhook confirms. Simulated mode (no
     * Stripe keys): paid straight away with no real money.
     */
    public function storePurchase(Request $request, CreditLedger $ledger, FormSubmissions $forms): Response
    {
        Gate::authorize('manage-employer-program');
        $employer = $this->employer() ?? abort(404);

        $data = $request->validate([
            'purchase_amount' => ['required', self::DOLLARS, 'not_regex:/^0+(\.0+)?$/'],
        ], $this->messages());
        $cents = Money::toCents($data['purchase_amount']);

        // The shared demo employer login has a smaller cap, so a judge can't add
        // $999,999.99 and distort Where the Money Is. Checked before anything is written.
        $cap = (int) config('demo.employer_purchase_cap_cents');
        // A sandbox employer (ADR 0045) has the same cap.
        if ((DemoLogins::isSharedLogin($request->user()) || Sandbox::active()) && $cents > $cap) {
            throw ValidationException::withMessages(['purchase_amount' => 'The demo employer can buy up to '.Money::format($cap).' at a time.']);
        }

        // Refused before anything is written, so no purchase is left waiting (ADR 0051).
        if (StripeMode::blocked()) {
            return redirect()->to(route('employer.dashboard').'#buy')->withInput()->with('error', PaymentsBlocked::MESSAGE);
        }

        return $forms->once($request, FormSubmissions::BUY, ['employer' => $employer->id, 'cents' => $cents],
            fn (FormAttempt $attempt) => $this->buy($request->user(), $ledger, $employer, $cents, $attempt));
    }

    /**
     * One purchase. "Done" is saved with it, before Stripe is asked for anything
     * (ADR 0052), so an attempt that was given up on never reaches Stripe.
     * Null: the usual answer (FormResults).
     */
    private function buy(User $by, CreditLedger $ledger, Employer $employer, int $cents, FormAttempt $attempt): ?RedirectResponse
    {
        $sandboxCheckout = ! StripeMode::active() && SandboxCheckout::applies();

        $purchase = DB::transaction(function () use ($by, $ledger, $employer, $cents, $attempt, $sandboxCheckout) {
            $purchase = $ledger->requestPurchase($employer, $cents);
            if (! StripeMode::active() && ! $sandboxCheckout) {
                $ledger->payPurchase($purchase);   // simulated: bought and paid together, or neither
            }
            AuditLog::record(AuditAction::CreditsBought, $by, $purchase, ['amount_cents' => $cents]);
            $attempt->finish(['credit_purchase_id' => $purchase->id]);

            return $purchase;
        });

        if (! $sandboxCheckout) {
            return null;
        }

        // A sandbox with its own Stripe test account (ADR 0045 addendum): Stripe's card
        // form on this page when its publishable key is set, otherwise Stripe's hosted page.
        $why = null;
        $embedded = SandboxStripe::embeddedAvailable();
        try {
            if (($opened = app(SandboxCheckout::class)->start($purchase, $embedded)) !== null) {
                return $embedded
                    ? redirect()->to(route('employer.dashboard', ['pay' => $purchase->reference]).'#buy')
                    : redirect()->away($opened);
            }
        } catch (SandboxCheckoutUnavailable|StripeGatewayException $e) {
            // A new purchase whose Checkout never opened: nobody can pay it at Stripe, so simulating it is safe.
            $why = $e instanceof SandboxCheckoutUnavailable ? $e->getMessage() : 'Stripe could not be reached';
        }

        $ledger->payPurchase($purchase);

        return redirect()->to(route('employer.dashboard').'#credits')->with('status',
            Money::format($purchase->amount_cents)." in credits added (simulated, no real money, {$purchase->reference}".self::feeClause($purchase, 'paid').').'
            .($why !== null ? " {$why}, so this payment was simulated." : '').' Ready to give.');
    }

    /**
     * Back from Stripe's hosted Checkout in a sandbox (ADR 0045 addendum).
     * Records the purchase in this sandbox only, once, and only if Stripe
     * says it is paid and everything matches (SandboxCheckout::confirm).
     * A 404 outside a sandbox; never touches the live database or Stripe account.
     */
    public function sandboxReturn(Request $request, CreditPurchase $purchase, SandboxCheckout $checkout): RedirectResponse
    {
        abort_unless(Sandbox::active(), 404);
        $this->authorizeOwn($purchase);

        if (! SandboxCheckout::applies()) {
            return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Stripe isn't switched on in this sandbox now, so nothing was recorded for {$purchase->reference}.");
        }

        $sessionId = $request->query('session_id');

        return $this->afterSandboxConfirm($purchase, $checkout->confirm($purchase, is_string($sessionId) ? $sessionId : null));
    }

    private function afterSandboxConfirm(CreditPurchase $purchase, string $outcome): RedirectResponse
    {
        $ref = $purchase->reference;
        $to = redirect()->to(route('employer.dashboard').'#credits');

        return match ($outcome) {
            SandboxCheckout::RECORDED => $to->with('status', Money::format($purchase->amount_cents)." in credits added (Stripe test mode, separate sandbox account, {$ref}"
                .self::feeClause($purchase->refresh(), 'charged').'). Ready to give.'),
            SandboxCheckout::ALREADY_PAID => $to->with('status', "{$ref} is already paid. Nothing more was recorded."),
            SandboxCheckout::CANCELLED => $to->with('error', "{$ref} was cancelled, so nothing was recorded."),
            SandboxCheckout::NOT_PAID => $to->with('notice', "Stripe hasn't confirmed a payment for {$ref}, so nothing was recorded. Press Continue paying under Purchases to finish it."),
            SandboxCheckout::UNREACHABLE => $to->with('error', "Couldn't reach Stripe to confirm {$ref}. Nothing was recorded yet: press Continue paying under Purchases to check again."),
            default => $to->with('error', "That Stripe payment didn't match {$ref}, so nothing was recorded."),
        };
    }

    /**
     * Stripe's embedded Checkout asks for this (resources/js/checkout.js):
     * the client secret for the purchase's Checkout. Opening it writes
     * nothing to the ledger.
     */
    public function checkout(CreditPurchase $purchase, StripeCheckout $checkout): JsonResponse
    {
        $this->authorizeOwn($purchase);
        // Live Stripe, or a sandbox's embedded form on its own account (never both: a sandbox blanks the live keys).
        $sandbox = ! StripeMode::active() && SandboxStripe::embeddedAvailable();
        abort_unless(StripeMode::active() || $sandbox, 404);

        try {
            return response()->json(['client_secret' => $sandbox
                // Only the saved, still-open Checkout: this never opens a new one (storePurchase / payPurchase do).
                ? app(SandboxCheckout::class)->clientSecret($purchase)
                : $checkout->start($purchase)]);
        } catch (InvalidArgumentException|StripeGatewayException $e) {
            return response()->json(['message' => "Payment didn't start: {$e->getMessage()} No new charge was made."], 422);
        }
    }

    /** "Confirming with Stripe…" asks this every few seconds until the webhook has decided. Reads only. */
    public function purchaseStatus(CreditPurchase $purchase): JsonResponse
    {
        Gate::authorize('view', $purchase);

        return response()->json([
            'status' => in_array($purchase->status, CreditPurchase::PAID_STATUSES, true) ? 'paid' : $purchase->status,
            'error' => $purchase->payment_error,
        ]);
    }

    /**
     * "Continue paying" / "Try again" on a pending purchase. Stripe test
     * mode: the old Checkout is closed first, then a fresh one opens on this
     * page; if Stripe already has the payment, we wait for it instead.
     * Simulated mode: marks it paid with no real money, as before.
     */
    public function payPurchase(Request $request, CreditPurchase $purchase, CreditLedger $ledger, StripeCheckout $checkout): RedirectResponse
    {
        $this->authorizeOwn($purchase);
        if ($purchase->isPending()) {
            DB::transaction(fn () => AuditLog::record(AuditAction::PurchasePaymentStarted, $request->user(), $purchase, ['amount_cents' => $purchase->amount_cents]));
        }

        if (StripeMode::active()) {
            if (! $purchase->isPending()) {
                return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Nothing changed: {$purchase->reference} is ".($purchase->isCancelled() ? 'cancelled' : 'already paid').'.');
            }

            try {
                $fresh = $checkout->restart($purchase);
            } catch (StripeGatewayException $e) {
                return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Payment didn't start: {$e->getMessage()} Nothing was charged; {$purchase->reference} is still pending.");
            }

            return $fresh
                ? redirect()->to(route('employer.dashboard', ['pay' => $purchase->reference]).'#buy')
                : redirect()->to(route('employer.dashboard', ['checkout' => 'returned', 'purchase' => $purchase->reference]).'#buy');
        }

        // A sandbox with its own Stripe test account: back to Stripe's card form (or its
        // hosted page: no publishable key, or hosted=1 after the card form failed to
        // load), or record it if Stripe already has it.
        $why = null;
        if (SandboxCheckout::applies() && $purchase->isPending()) {
            $sandbox = app(SandboxCheckout::class);
            $embedded = SandboxStripe::embeddedAvailable() && ! $request->boolean('hosted');
            try {
                $url = $sandbox->start($purchase, $embedded);
            } catch (StripeGatewayException $e) {
                return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Payment didn't start: {$e->getMessage()} Nothing was charged; {$purchase->reference} is still pending.");
            } catch (SandboxCheckoutUnavailable $e) {
                // start() refuses only after checking the old Checkout (if any) has expired, so nothing is payable at Stripe.
                $url = false;
                $why = $e->getMessage();
            }

            if (is_string($url)) {
                return $embedded
                    ? redirect()->to(route('employer.dashboard', ['pay' => $purchase->reference]).'#buy')
                    : redirect()->away($url);
            }
            if ($url === null) {
                return $this->afterSandboxConfirm($purchase, $sandbox->confirm($purchase, checkUrl: false));
            }
        }

        try {
            $ledger->payPurchase($purchase);
        } catch (InvalidArgumentException $e) {
            return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Nothing changed: {$e->getMessage()}");
        }

        return redirect()->to(route('employer.dashboard').'#credits')->with('status',
            Money::format($purchase->amount_cents)." in credits added (simulated, no real money, {$purchase->reference}".self::feeClause($purchase, 'paid').').'
            .($why !== null ? " {$why}, so this payment was simulated." : '').' Ready to give.');
    }

    /**
     * "Cancel payment". The purchase is cancelled only once Stripe confirms
     * its Checkout can't take a payment any more; if Stripe already has the
     * payment, it is confirmed instead. Never touches the ledger.
     */
    public function cancelPurchase(Request $request, CreditPurchase $purchase, StripeCheckout $checkout): Response
    {
        $this->authorizeOwn($purchase);

        if (! $purchase->isPending()) {
            return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Nothing changed: {$purchase->reference} is ".($purchase->isCancelled() ? 'already cancelled' : 'already paid').'.');
        }

        // Its card form may still be open at Stripe, and Stripe can't be asked to close it now: someone could pay a cancelled purchase.
        if (StripeMode::blocked() && $purchase->stripe_checkout_session_id !== null) {
            return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Payments aren't available right now, so {$purchase->reference} can't be cancelled yet. Nothing was charged and nothing changed.");
        }

        if ($ask = Confirmations::cancelPurchase($purchase)->unconfirmed($request)) {
            return $ask;
        }

        if (StripeMode::active()) {
            try {
                $closed = $checkout->close($purchase);
            } catch (StripeGatewayException $e) {
                return redirect()->to(route('employer.dashboard', ['pay' => $purchase->reference]).'#buy')->with('error', "Couldn't cancel: {$e->getMessage()} Nothing was charged and nothing changed.");
            }

            if (! $closed) {
                return redirect()->to(route('employer.dashboard', ['checkout' => 'returned', 'purchase' => $purchase->reference]).'#buy')->with('notice',
                    "Stripe already has the payment for {$purchase->reference}, so it can't be cancelled. The credits arrive once Stripe confirms it.");
            }
        }

        // A sandbox with its own Stripe test account: close its Checkout first; if Stripe has the money, record it instead.
        if (SandboxCheckout::applies()) {
            $sandbox = app(SandboxCheckout::class);
            try {
                $closed = $sandbox->close($purchase);
            } catch (StripeGatewayException $e) {
                return redirect()->to(route('employer.dashboard').'#credits')->with('error', "Couldn't cancel: {$e->getMessage()} Nothing was charged and nothing changed.");
            }

            if (! $closed) {
                return $this->afterSandboxConfirm($purchase, $sandbox->confirm($purchase, checkUrl: false));
            }
        }

        DB::transaction(function () use ($request, $purchase) {
            if (CreditPurchase::cancelIfPending($purchase->id) === 1) {
                AuditLog::record(AuditAction::PurchaseCancelled, $request->user(), $purchase, ['amount_cents' => $purchase->amount_cents]);
            }
        });

        return redirect()->to(route('employer.dashboard', ['cancelled' => $purchase->reference]).'#buy')->with('notice',
            'Payment cancelled. Nothing was charged for '.$purchase->reference.' ('.Money::format($purchase->amount_cents).' in credits).');
    }

    /** Another employer's purchase is a 404 first (CreditPurchasePolicy); then judges get their read-only 403. */
    private function authorizeOwn(CreditPurchase $purchase): void
    {
        Gate::authorize('manage', $purchase);
        Gate::authorize('manage-employer-program');
    }

    public function allocate(Request $request, CreditLedger $ledger, FormSubmissions $forms): Response
    {
        Gate::authorize('manage-employer-program');
        $employer = $this->employer() ?? abort(404);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['individual', 'bulk'])],
            'occasion' => ['required', Rule::enum(Occasion::class)->only($employer->organizationKind()->occasions())],
            'amount' => ['required', self::DOLLARS, 'not_regex:/^0+(\.0+)?$/'],
            'employee_id' => ['required_if:mode,individual', 'nullable', 'integer'],
            'recipients' => ['required_if:mode,bulk', 'nullable', Rule::in(['all', 'selected'])],
            'employee_ids' => ['required_if:recipients,selected', 'array'],
            'employee_ids.*' => ['integer'],
        ], $this->messages() + [
            'employee_id.required_if' => 'Choose an employee.',
            'employee_ids.required_if' => 'Tick at least one employee, or choose everyone enrolled.',
        ]);

        // What was asked for, not who it reaches: "everyone" sent again after the roster changed is still the same form.
        $asked = ['employer' => $employer->id, 'occasion' => $data['occasion'], 'cents' => Money::toCents($data['amount']), 'to' => match (true) {
            $data['mode'] === 'individual' => [(int) $data['employee_id']],
            $data['recipients'] === 'all' => 'all',
            default => collect($data['employee_ids'])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all(),
        }];

        return $forms->once($request, FormSubmissions::GIVE, $asked, fn (FormAttempt $attempt) => $this->give($request->user(), $ledger, $employer, $data, $attempt));
    }

    /** @param  array<string, mixed>  $data */
    private function give(User $by, CreditLedger $ledger, Employer $employer, array $data, FormAttempt $attempt): ?RedirectResponse
    {
        $employees = match (true) {
            $data['mode'] === 'individual' => $employer->employees()->whereKey($data['employee_id'])->get(),
            // "Everyone enrolled" means everyone who receives credits: not opted out (ADR 0046), not left, with access (ADR 0061).
            // Choosing one of them directly is refused by CreditLedger, with nothing given or charged.
            $data['recipients'] === 'all' => $employer->employees()->receivingCredits()->orderBy('id')->get(),
            default => $employer->employees()->whereKey($data['employee_ids'])->orderBy('id')->get(),
        };

        if ($employees->isEmpty()) {
            return back()->withInput()->withErrors(['employee_id' => 'Choose an employee from your team.']);
        }

        try {
            DB::transaction(function () use ($by, $ledger, $employer, $employees, $data, $attempt) {
                $gifts = $ledger->allocateMany($employer, $employees, Money::toCents($data['amount']), Occasion::from($data['occasion']));
                $each = Money::toCents($data['amount']);
                AuditLog::record(AuditAction::CreditsGiven, $by, $employer, ['employees' => count($gifts), 'each_cents' => $each,
                    'total_cents' => $each * count($gifts), 'occasion' => $data['occasion']]);
                $attempt->finish(['allocation_ids' => array_map(fn (CreditAllocation $gift) => $gift->id, $gifts)]);
            });
        } catch (EmployeeOptedOut|EmployeeCantReceive $e) {
            $field = $data['mode'] === 'individual' ? 'employee_id' : 'employee_ids';

            return redirect()->to(route('employer.dashboard').'#allocate')->withInput()->withErrors([$field => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            return redirect()->to(route('employer.dashboard').'#allocate')->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return null;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'regex' => 'Enter an amount in dollars, like 150 or 12.50.',
            'not_regex' => 'Enter an amount greater than zero.',
            'required' => 'This is required.',
        ];
    }
}
