<?php

namespace App\Services\Forms;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Http\Controllers\Employer\EmployerDashboardController;
use App\Models\CreditAllocation;
use App\Models\CreditPurchase;
use App\Models\FormSubmission;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Support\CurrentOrganization;
use App\Support\Money;
use App\Support\PaymentStatus;
use App\Support\PayoutOutcome;
use App\Support\StripeMode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a sent form leads and what it says (ADR 0052), worked out from the
 * record it made. The first answer and a repeat's come from the same code, so
 * they can't disagree. Only reads. The caller has checked whose it is.
 * Orders, pay codes, gifts and purchases are here; the rest in RecordResults.
 */
class FormResults
{
    public const SENT_BEFORE = ' You had already sent this, so nothing more was done.';

    /** What it made was deleted since (a roster row, an old message). */
    public const GONE = 'You had already sent this, so nothing was done. What it made has been removed since.';

    public function __construct(private RecordResults $records) {}

    /** @param  ?string  $sentKey  the form's own key, to show an application's private link again */
    public function show(FormSubmission $done, bool $repeat = false, ?string $sentKey = null): Response
    {
        try {
            [$to, $key, $message] = $this->answer($done, $repeat, $sentKey);
        } catch (ModelNotFoundException) {
            return $this->home($done->action)->with('notice', self::GONE);
        }

        return $key === null ? $to : $to->with($key, $message.($repeat && ! RecordResults::saysSo($done) ? self::SENT_BEFORE : ''));
    }

    /** @return array{Response, ?string, ?string} the answer, the kind of message, and the message */
    private function answer(FormSubmission $done, bool $repeat, ?string $sentKey): array
    {
        return match ($done->action) {
            FormSubmissions::ORDER => $this->order(Redemption::with(['merchant', 'items'])->findOrFail($done->result['redemption_id'])),
            FormSubmissions::PAY_CODE => $this->payCode(PayCode::with('merchant')->findOrFail($done->result['pay_code_id'])),
            FormSubmissions::GIVE, FormSubmissions::BUILDING_GIFT => $this->gift($done->result['allocation_ids']),
            FormSubmissions::MONTHLY => $this->monthly($done->result['allocation_ids']),
            FormSubmissions::BUY => $this->purchase(CreditPurchase::findOrFail($done->result['credit_purchase_id'])),
            default => $this->records->show($done, $repeat, $sentKey),
        };
    }

    /**
     * May the person who sent it still see it? Not once their access was
     * removed, nor while they act for another employer. (Sending the form
     * again is already checked: the employer is part of what was asked.)
     */
    public function maySee(FormSubmission $done): bool
    {
        if (! in_array($done->action, [FormSubmissions::ORDER, FormSubmissions::PAY_CODE, FormSubmissions::GIVE, FormSubmissions::BUILDING_GIFT, FormSubmissions::MONTHLY, FormSubmissions::BUY], true)) {
            return $this->records->maySee($done);
        }
        $current = app(CurrentOrganization::class);
        $employerId = match ($done->action) {
            FormSubmissions::ORDER, FormSubmissions::PAY_CODE => null,
            FormSubmissions::GIVE, FormSubmissions::BUILDING_GIFT, FormSubmissions::MONTHLY => CreditAllocation::whereKey($done->result['allocation_ids'])->value('employer_id'),
            FormSubmissions::BUY => CreditPurchase::whereKey($done->result['credit_purchase_id'])->value('employer_id'),
        };

        return $employerId === null ? $current->forRole(Role::Employee) !== null : $current->employer()?->id === (int) $employerId;
    }

    /** The page the form is on. */
    public function home(string $action): RedirectResponse
    {
        return match ($action) {
            FormSubmissions::ORDER => redirect()->to(route('employee.wallet').'#redeem'),
            FormSubmissions::PAY_CODE => redirect()->to(route('employee.wallet', ['tab' => 'in-person']).'#pay'),
            FormSubmissions::GIVE => redirect()->to(route('employer.dashboard').'#allocate'),
            FormSubmissions::BUILDING_GIFT => redirect()->route('building.give'),
            FormSubmissions::MONTHLY => redirect()->route('employer.monthly'),
            FormSubmissions::BUY => redirect()->to(route('employer.dashboard').'#buy'),
            default => $this->records->home($action),
        };
    }

    /** @return array{RedirectResponse, ?string, ?string} where to go, the kind of message, and the message */
    private function order(Redemption $redemption): array
    {
        $for = $redemption->itemsSummary();
        $at = Money::format($redemption->amount_cents).($for ? " ({$for})" : '')." at {$redemption->merchant->name}";

        return [redirect()->route('employee.wallet')->with('redemption_id', $redemption->id), ...match (true) {
            $redemption->isApproved() => ['status', "{$at} approved. ".PayoutOutcome::sentence($redemption)],
            // Only a late repeat can find this: a person has decided since.
            $redemption->isRejected() => ['notice', "{$at} waited for a person and was not approved. ".PaymentStatus::of($redemption)->employeeCharged()],
            default => ['notice', "{$at} is waiting for a person. ".PaymentStatus::of($redemption)->employeeCharged()],
        }];
    }

    /** @return array{RedirectResponse, ?string, ?string} */
    private function payCode(PayCode $code): array
    {
        if (! $code->isLive()) {
            // Used, cancelled or expired since: the page says which, and shows the payment if there is one.
            return [redirect()->to(route('employee.wallet', ['pay_code' => $code->id]).'#wallet-tabs'), null, null];
        }

        return [redirect()->to(route('employee.wallet', ['tab' => 'in-person']).'#pay'), 'status',
            'Pay code ready for '.Money::format($code->amount_cents)." at {$code->merchant->name}. Show it to the cashier."];
    }

    /**
     * @param  list<int>  $ids
     * @return array{RedirectResponse, ?string, ?string}
     */
    private function gift(array $ids): array
    {
        $gifts = CreditAllocation::with(['employee', 'employer'])->whereKey($ids)->orderBy('id')->get();
        $first = $gifts->firstOrFail();

        // "$50.00 sent to J.R." / "$50.00 birthday credit sent to each of 12 employees ($600.00 in all)". Initials only.
        $what = Money::format($first->amount_cents).($first->occasion === Occasion::Monthly ? '' : ' '.strtolower($first->occasion->shortLabel()).' credit');

        return [$first->employer->isBuilding() ? redirect()->route('building.home') : redirect()->to(route('employer.dashboard').'#allocate'), 'status', $gifts->count() === 1
            ? $what.' sent to '.$first->employee->initials().' They can spend it now.'
            : $what.' sent to each of '.$gifts->count().' '.$first->employer->organizationKind()->people().' ('.Money::format((int) $gifts->sum('amount_cents')).' in all). They can spend it now.'];
    }

    /**
     * One approval of "Repeat last month" (ADR 0061); the amounts may differ.
     *
     * @param  list<int>  $ids
     * @return array{RedirectResponse, ?string, ?string}
     */
    private function monthly(array $ids): array
    {
        $gifts = CreditAllocation::whereKey($ids)->orderBy('id')->get();
        $first = $gifts->firstOrFail();
        $month = $first->allocated_at->copy()->setTimezone(config('fraud.timezone'))->format('F');

        return [redirect()->route('employer.monthly'), 'status', "Done: {$month}'s credits went to ".($gifts->count() === 1 ? '1 person' : $gifts->count().' people')
            .', '.Money::format((int) $gifts->sum('amount_cents')).' in all. They can spend them now.'];
    }

    /** @return array{RedirectResponse, ?string, ?string} */
    private function purchase(CreditPurchase $purchase): array
    {
        $to = redirect()->to(route('employer.dashboard').'#credits');
        $what = Money::format($purchase->amount_cents).' in credits';

        return match (true) {
            $purchase->isPending() && StripeMode::active() => [redirect()->to(route('employer.dashboard', ['pay' => $purchase->reference]).'#buy'), null, null],
            $purchase->isPending() => [$to, 'notice', "{$what} ({$purchase->reference}): the purchase is saved but not paid yet. Press Continue paying under Purchases."],
            $purchase->isCancelled() => [$to, 'notice', "{$what} ({$purchase->reference}): that purchase was cancelled, so nothing was charged."],
            $purchase->isStripe() => [$to, 'status', "{$what} added (Stripe test mode, {$purchase->reference}".EmployerDashboardController::feeClause($purchase, 'charged').'). Ready to give.'],
            default => [$to, 'status', "{$what} added (simulated, no real money, {$purchase->reference}".EmployerDashboardController::feeClause($purchase, 'paid').'). Ready to give.'],
        };
    }
}
