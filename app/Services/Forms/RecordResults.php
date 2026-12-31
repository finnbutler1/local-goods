<?php

namespace App\Services\Forms;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\Money\WhereTheMoneyIsController;
use App\Models\ContactReply;
use App\Models\Correction;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\EmployerApplication;
use App\Models\FormSubmission;
use App\Models\Invitation;
use App\Models\MerchantApplication;
use App\Models\MerchantChangeRequest;
use App\Models\MerchantProduct;
use App\Models\MerchantReviewDecision;
use App\Models\OperatingSweep;
use App\Models\OrganizationMembership;
use App\Models\PayrollCorrection;
use App\Services\Districts\MerchantApplications;
use App\Services\Eligibility\MerchantCandidates;
use App\Services\Employers\EmployerApplications;
use App\Services\Sandbox\SandboxDistricts;
use App\Support\CurrentOrganization;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * FormResults for everything that isn't an order, a pay code, a gift or a
 * purchase (ADR 0052): applications, messages, invites, refund requests,
 * sweeps and small records. Only reads.
 */
class RecordResults
{
    /** Finn's wording. The link itself is shown once and only its hash is kept, so it can't be shown again. */
    public const INVITE_MADE = 'Invite already made; press New link if you didn\'t get the link.';

    public const LINK_MADE = 'New link already made; press New link again if you didn\'t get it.';

    private const INVITES = [
        FormSubmissions::EMPLOYER_INVITE => 'employer.people', FormSubmissions::EMPLOYER_NEW_LINK => 'employer.people',
        FormSubmissions::BID_INVITE => 'bid-admin.people', FormSubmissions::BID_NEW_LINK => 'bid-admin.people',
        FormSubmissions::ADMIN_INVITE => 'admin.invitations', FormSubmissions::ADMIN_NEW_LINK => 'admin.invitations',
    ];

    private const NEW_LINKS = [FormSubmissions::EMPLOYER_NEW_LINK, FormSubmissions::BID_NEW_LINK, FormSubmissions::ADMIN_NEW_LINK];

    /** @return array{Response, ?string, ?string} the answer, the kind of message, and the message */
    public function show(FormSubmission $done, bool $repeat, ?string $sentKey): array
    {
        $id = $done->result['id'];
        $home = $this->home($done->action);

        return match ($done->action) {
            FormSubmissions::CONTACT => [$home, 'status', ContactController::SENT],
            FormSubmissions::FEEDBACK => [$home, 'status', 'Thanks, your feedback was sent.'],
            FormSubmissions::SHOP_APPLICATION, FormSubmissions::EMPLOYER_APPLICATION => [$this->application($done, $repeat, $sentKey), null, null],
            FormSubmissions::SANDBOX_SHOP => [response()->view('sandbox.apply', ['district' => app(SandboxDistricts::class)->current(), 'application' => MerchantApplication::findOrFail($id), 'sent' => true]), null, null],
            FormSubmissions::SANDBOX_EMPLOYER => [$home, null, null],
            FormSubmissions::PAYROLL_CORRECTION => $this->payrollCorrection(PayrollCorrection::findOrFail($id)),
            FormSubmissions::GROUP => [$home, 'status', 'Added the group. Nobody is in it yet.'],
            FormSubmissions::UPLOAD => $this->uploaded($done->result['ids']),
            FormSubmissions::ROSTER => [$home, 'status', 'Added '.($added = Employee::findOrFail($id))->publicLabel().($added->employer?->isBuilding() ? '' : ' to the roster').'. You can now invite them.'],
            FormSubmissions::MENU_ITEM => $this->menuItem(MerchantProduct::findOrFail($id)),
            FormSubmissions::SHOP_CHANGE => [$home, ...self::shopChange(MerchantChangeRequest::findOrFail($id))],
            FormSubmissions::CHANGELOG => [$home, 'status', 'Published. Reviewers will see it on their next visit.'],
            FormSubmissions::CONTACT_REPLY => $this->reply(ContactReply::findOrFail($id)),
            FormSubmissions::COLLUSION_EXAMPLE => [redirect()->to(route('bid-admin.dashboard').'#redemption-'.$id)->with('collusion_example', $id), null, null],
            FormSubmissions::CANDIDATE => $this->candidate(MerchantReviewDecision::findOrFail($id)),
            FormSubmissions::SWEEP => [$home, ...WhereTheMoneyIsController::sweepOutcome(OperatingSweep::findOrFail($id))],
            FormSubmissions::REFUND_ORDER, FormSubmissions::REFUND_SALE, FormSubmissions::PAYOUT_QUESTION, FormSubmissions::REFUND_CREDITS => [$home, ...$this->asked($done->action, Correction::findOrFail($id))],
            default => [redirect()->to(route(self::INVITES[$done->action]).'#pending-invites'), 'notice', in_array($done->action, self::NEW_LINKS, true) ? self::LINK_MADE : self::INVITE_MADE],
        };
    }

    /** Do these messages already say it was sent before? */
    public static function saysSo(FormSubmission $done): bool
    {
        return isset(self::INVITES[$done->action]);
    }

    public function maySee(FormSubmission $done): bool
    {
        $current = app(CurrentOrganization::class);
        $id = $done->result['id'];
        $user = auth()->user();
        $merchant = fn (?int $merchantId) => $current->forRole(Role::Merchant)?->organization_id === $merchantId;
        $employer = fn (?int $employerId) => $employerId !== null && $current->employer()?->id === $employerId;

        return match ($done->action) {
            FormSubmissions::ROSTER, FormSubmissions::UPLOAD => $employer(Employee::whereKey($id)->value('employer_id')),
            FormSubmissions::PAYROLL_CORRECTION => $employer(PayrollCorrection::whereKey($id)->value('employer_id')),
            FormSubmissions::GROUP => $employer(EmployeeGroup::whereKey($id)->value('employer_id')),
            FormSubmissions::REFUND_CREDITS => $employer(Correction::whereKey($id)->value('employer_id')),
            FormSubmissions::MENU_ITEM => $merchant(MerchantProduct::whereKey($id)->value('merchant_id')),
            FormSubmissions::SHOP_CHANGE => $merchant(MerchantChangeRequest::whereKey($id)->value('merchant_id')),
            FormSubmissions::REFUND_SALE, FormSubmissions::PAYOUT_QUESTION => $merchant(Correction::whereKey($id)->value('merchant_id')),
            FormSubmissions::REFUND_ORDER => $current->forRole(Role::Employee) !== null,
            FormSubmissions::EMPLOYER_INVITE, FormSubmissions::EMPLOYER_NEW_LINK => $employer(Invitation::whereKey($id)
                ->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->value('organization_id')),
            FormSubmissions::BID_INVITE, FormSubmissions::BID_NEW_LINK, FormSubmissions::COLLUSION_EXAMPLE, FormSubmissions::CANDIDATE => $user?->hasRole(Role::BidAdmin, Role::PlatformAdmin) ?? false,
            FormSubmissions::CHANGELOG, FormSubmissions::CONTACT_REPLY, FormSubmissions::SWEEP,
            FormSubmissions::ADMIN_INVITE, FormSubmissions::ADMIN_NEW_LINK => $user?->hasRole(Role::PlatformAdmin) ?? false,
            // The browser session, login or sandbox that sent it is the only thing that matters.
            default => true,
        };
    }

    public function home(string $action): RedirectResponse
    {
        return redirect()->to(match ($action) {
            FormSubmissions::CONTACT => route('contact'),
            FormSubmissions::SHOP_APPLICATION => route('apply'),
            FormSubmissions::EMPLOYER_APPLICATION => route('employers.apply'),
            FormSubmissions::SANDBOX_SHOP => route('sandbox.apply'),
            FormSubmissions::SANDBOX_EMPLOYER => route('sandbox.employers.apply'),
            // The button is on every page: back to the one it was sent from.
            FormSubmissions::FEEDBACK => str_contains(url()->previous(), '/checking/') ? route('dashboard') : url()->previous(route('dashboard')),
            FormSubmissions::ROSTER => route('employer.people').'#roster',
            FormSubmissions::UPLOAD => route('employer.upload'),
            FormSubmissions::PAYROLL_CORRECTION => route('employer.payroll-tax').'#gifts',
            FormSubmissions::GROUP => route('employer.groups').'#groups',
            FormSubmissions::MENU_ITEM => route('merchant.menu').'#add',
            FormSubmissions::SHOP_CHANGE => route('merchant.details'),
            FormSubmissions::CHANGELOG => route('admin.changelog.index'),
            FormSubmissions::CONTACT_REPLY => route('admin.contact.index'),
            FormSubmissions::COLLUSION_EXAMPLE => route('bid-admin.dashboard'),
            FormSubmissions::CANDIDATE => route('bid-admin.merchants'),
            FormSubmissions::SWEEP => route('money').'#sweep',
            FormSubmissions::REFUND_ORDER => route('employee.wallet').'#recent-heading',
            FormSubmissions::REFUND_SALE => route('merchant.dashboard').'#received',
            FormSubmissions::PAYOUT_QUESTION => route('merchant.dashboard').'#payouts-heading',
            FormSubmissions::REFUND_CREDITS => route('employer.dashboard').'#refund-credits',
            FormSubmissions::EMPLOYER_NEW_LINK, FormSubmissions::BID_NEW_LINK, FormSubmissions::ADMIN_NEW_LINK => route(self::INVITES[$action]).'#pending-invites',
            default => route(self::INVITES[$action]).'#invite',
        });
    }

    /** The page after applying. The private link is worked out again from the form's own key, and only that key's sender gets here. */
    private function application(FormSubmission $done, bool $repeat, ?string $sentKey): Response
    {
        $shop = $done->action === FormSubmissions::SHOP_APPLICATION;
        $application = $shop ? MerchantApplication::findOrFail($done->result['id']) : EmployerApplication::findOrFail($done->result['id']);
        $token = is_string($sentKey) && hash_equals($done->key_hash, hash('sha256', $sentKey)) ? FormKey::linkToken($sentKey) : null;

        return response()->view($shop ? 'apply.sent' : 'employers.apply.sent', [
            'link' => $token === null ? null : ($shop ? MerchantApplications::statusLink($application, $token) : EmployerApplications::statusLink($application, $token)),
            'application' => $application,
            'repeat' => $repeat,
        ]);
    }

    /** @return array{RedirectResponse, string, string} */
    private static function shopChange(MerchantChangeRequest $change): array
    {
        return $change->isOpen() ? ['status', 'Sent. Nothing changes until a person approves it.'] : ['notice', $change->kindLabel().': '.lcfirst($change->statusLabel()).'.'];
    }

    /** @return array{RedirectResponse, string, string} */
    private function menuItem(MerchantProduct $product): array
    {
        return [redirect()->to(route('merchant.menu').'#product-'.$product->id), 'status', "{$product->name} added to the menu at ".Money::format($product->price_cents).'.'];
    }

    /**
     * @param  list<int>  $ids  who an uploaded list added (ADR 0061)
     * @return array{RedirectResponse, string, string}
     */
    private function uploaded(array $ids): array
    {
        $to = Employee::findOrFail($ids[0])->employer?->isBuilding() ? '.' : ' to the roster.';
        $added = 'Added '.(count($ids) === 1 ? '1 person' : count($ids).' people').$to;
        $waiting = Employee::whereKey($ids)->whereNotNull('invite_email')->count();

        return [redirect()->to(route('employer.upload').'#invites'), 'status', $added.' Nobody was invited or given credits yet.'.($waiting > 0 ? ' Send their invites below.' : '')];
    }

    /** @return array{RedirectResponse, string, string} */
    private function payrollCorrection(PayrollCorrection $correction): array
    {
        return [redirect()->route('employer.payroll-tax.gift', $correction->credit_allocation_id), 'status',
            'Recorded: '.lcfirst($correction->kind->label()).'. It is in the payroll file for '.$correction->recordedOn()->format('F j, Y').'. No credits moved.'];
    }

    /** @return array{RedirectResponse, string, string} */
    private function reply(ContactReply $reply): array
    {
        $to = redirect()->to(route('admin.contact.index')."#contact-message-{$reply->contact_message_id}");

        return $reply->status === EmailSendStatus::Sent
            ? [$to, 'status', "Reply to message #{$reply->contact_message_id} sent and saved."]
            : [$to, 'error', "Reply to message #{$reply->contact_message_id} saved but not sent. {$reply->status->label()}."];
    }

    /** @return array{RedirectResponse, string, string} */
    private function candidate(MerchantReviewDecision $decision): array
    {
        $name = MerchantCandidates::load()[$decision->candidate_id]['name'] ?? 'This candidate';

        return [redirect()->to(route('bid-admin.merchants').'#candidate-'.$decision->candidate_id), 'status',
            "{$name}: {$decision->label()}. Recorded in the decision log. It is still a candidate, not a Local Goods participant."];
    }

    /** @return array{string, string} */
    private function asked(string $action, Correction $correction): array
    {
        $what = match ($action) {
            FormSubmissions::REFUND_ORDER => 'your '.Money::format($correction->redemption->amount_cents).' at '.$correction->redemption->merchant->name,
            FormSubmissions::REFUND_SALE => $correction->redemption->employee->initials().'\'s '.Money::format($correction->redemption->amount_cents),
            FormSubmissions::PAYOUT_QUESTION => 'your '.Money::format($correction->payout->amount_cents).' payout',
            FormSubmissions::REFUND_CREDITS => $correction->employer->name,
        };
        if ($correction->status !== Correction::STATUS_REQUESTED) {
            // Only a late repeat can find this: it was decided since.
            return ['notice', "Your request about {$what} was already decided: {$correction->statusLabel()}."];
        }

        return ['status', match ($action) {
            FormSubmissions::PAYOUT_QUESTION => "Question sent about {$what}. A Local Goods admin will check it with Stripe; the answer shows on it.",
            FormSubmissions::REFUND_CREDITS => "Refund of unspent credits requested for {$what}. A Local Goods admin will decide; the answer shows here.",
            default => "Refund requested for {$what}. A Local Goods admin will decide; the answer shows on it.",
        }];
    }
}
