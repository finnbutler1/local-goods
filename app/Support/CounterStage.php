<?php

namespace App\Support;

use App\Http\Controllers\Merchant\PayCodeController;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\PayCodes;
use Illuminate\Contracts\Session\Session;

/**
 * What the counter page shows now (ADR 0059): ready for a code, check the
 * amount, being checked, or the result. Worked out from the saved pay code
 * each time, never from what the browser thinks, so after a lost connection or
 * a reload it is still the truth, and "Hand over the order" is only ever said
 * about a saved payment.
 */
final class CounterStage
{
    public const READY = 'ready';

    public const REVIEW = 'review';

    public const CHECKING = 'checking';

    public const RESULT = 'result';

    /** A result stays on screen this long after Confirm: an old one could be taken for the next customer's. */
    public const RESULT_MINUTES = 2;

    public const UNFINISHED = 'The check on that payment didn\'t finish. Nothing was charged. Ask the customer for a new code.';

    private function __construct(
        public readonly string $name,
        public readonly Merchant $merchant,
        public readonly ?PayCode $payCode = null,
        public readonly ?Redemption $payment = null,
        public readonly ?string $message = null,
    ) {}

    /** For the pay code this session opened, if it is this shop's. */
    public static function now(Merchant $merchant, Session $session): self
    {
        app(PayCodes::class)->expireStale();
        $code = PayCode::with(['employee', 'redemption.employee', 'redemption.items', 'redemption.decision', 'redemption.merchant'])
            ->where('merchant_id', $merchant->id)->find($session->get(PayCodeController::SESSION_KEY));

        return match (true) {
            $code === null => new self(self::READY, $merchant),
            $code->status === PayCode::STATUS_ACTIVE => new self(self::REVIEW, $merchant, $code),
            $code->isUnfinished() => new self(self::READY, $merchant, message: self::UNFINISHED),
            $code->isBeingChecked() => new self(self::CHECKING, $merchant, $code),
            $code->redemption !== null && $code->used_at?->gt(now()->subMinutes(self::RESULT_MINUTES)) => new self(self::RESULT, $merchant, $code, $code->redemption),
            $code->status === PayCode::STATUS_EXPIRED => new self(self::READY, $merchant, message: PayCodes::NOT_VALID),
            default => new self(self::READY, $merchant),
        };
    }

    public function html(): string
    {
        return view('merchant.partials.counter-stage', ['stage' => $this])->render();
    }
}
