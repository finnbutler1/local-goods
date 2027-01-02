<?php

namespace App\Services\Reviews;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use App\Models\User;
use App\Support\OrderAlertCursor;
use App\Support\PaymentStatus;
use App\Support\SaleAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Telling an employee or a shop that a payment that waited has been decided
 * (ADR 0059): "Decided recently", and what an open page asks for every few
 * seconds. Only reads. The words are PaymentStatus's, read from the saved
 * payment, so they never say why it waited or why it was decided that way.
 *
 * A shop isn't told about a cancel: that is mostly the shop's own button.
 */
final class PaymentDecisions
{
    public const RECENT_DAYS = 7;

    public const MOST = 10;

    private function __construct(private Employee|Merchant $whose) {}

    public static function ofEmployee(Employee $employee): self
    {
        return new self($employee);
    }

    public static function ofMerchant(Merchant $merchant): self
    {
        return new self($merchant);
    }

    /**
     * What a page carries for the script, or null when it has nothing to ask:
     * every shop page (a new sale can wait at any time), and an employee's
     * page only while one of their payments waits. Never a judge's.
     *
     * @return array{url: string, after: int, scope: string}|null
     */
    public static function forPage(?User $user): ?array
    {
        if ($user === null || $user->isReadOnly()) {
            return null;
        }
        if ($user->hasRole(Role::Merchant)) {
            $whose = SaleAlert::merchantFor($user);
            $url = 'merchant.decisions';
        } elseif ($user->hasRole(Role::Employee)) {
            $whose = $user->employee;
            $whose = $whose?->redemptions()->where('status', Redemption::STATUS_UNDER_REVIEW)->exists() ? $whose : null;
            $url = 'employee.decisions';
        }

        return ($whose ?? null) === null ? null
            : ['url' => route($url), 'after' => (new self($whose))->latestId(), 'scope' => OrderAlertCursor::scope()];
    }

    /** @return Collection<int, array{id: int, text: string, at: string, heading: string, cents: int}> newest first */
    public function recent(): Collection
    {
        return $this->query()->where('decided_at', '>=', now()->subDays(self::RECENT_DAYS))
            ->orderByDesc('decided_at')->orderByDesc('id')->limit(self::MOST)->get()->map($this->row(...));
    }

    public function latestId(): int
    {
        return (int) $this->query()->max('id');
    }

    /**
     * Decided since `after`, for a page from the same database (a sandbox has
     * its own). `latest` is read first and caps the list, so no decision is
     * ever skipped without being listed or counted.
     *
     * @return array{latest: int, scope: string, count: int, text: ?string}
     */
    public function since(int $after, string $scope): array
    {
        $latest = $this->latestId();
        $new = $scope === OrderAlertCursor::scope()
            ? $this->query()->where('id', '>', $after)->where('id', '<=', $latest)->orderByDesc('id')->get()
            : collect();

        return [
            'latest' => $latest,
            'scope' => OrderAlertCursor::scope(),
            'count' => $new->count(),
            'text' => match ($new->count()) {
                0 => null,
                1 => $this->row($new->first())['text'],
                default => $new->count().' payments that were waiting have been decided. Latest: '.$this->row($new->first())['text'],
            },
        ];
    }

    private function query(): Builder
    {
        $mine = $this->whose instanceof Merchant ? 'merchant_id' : 'employee_id';

        return RedemptionDecision::query()->where('backfilled', false)
            ->when($this->whose instanceof Merchant, fn ($q) => $q->where('decision', '!=', RedemptionDecision::CANCEL))
            ->whereHas('redemption', fn ($q) => $q->where($mine, $this->whose->id))
            ->with(['redemption.merchant', 'redemption.employee', 'redemption.decision']);
    }

    /** @return array{id: int, text: string, at: string, heading: string, cents: int} */
    private function row(RedemptionDecision $decision): array
    {
        $status = PaymentStatus::of($decision->redemption);

        return [
            'id' => $decision->id,
            'text' => $this->whose instanceof Merchant ? $status->decidedForShop() : $status->decidedForEmployee(),
            'at' => $decision->decided_at->setTimezone('America/New_York')->format('M j, g:i A'),
            'heading' => $status->heading(),
            'cents' => $decision->redemption->amount_cents,
        ];
    }
}
