<?php

namespace App\Services\Auth;

use App\Enums\AuditAction;
use App\Enums\EmailSendStatus;
use App\Mail\AddressInUseEmail;
use App\Mail\ConfirmSignInEmail;
use App\Mail\SignInMovedEmail;
use App\Mail\SignInNoticeEmail;
use App\Models\Employee;
use App\Models\SignInEmailChange as Change;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Email\EmailOptOuts;
use App\Services\Email\Outbox;
use App\Support\DemoLogins;
use App\Support\DemoMailGuard;
use App\Support\EmailDelivery;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

use function Illuminate\Support\defer;

/**
 * The only place a login's addresses change (ADR 0061).
 *
 * By the person, signed in, with their password: add a personal email (links
 * go there from now on) or move the sign-in to it. A link to the new address
 * confirms it, opened while signed in, so a typing mistake never hands the
 * account to a stranger. The old address gets a notice with no link.
 *
 * By Local Goods, for someone who left and can't sign in: HR confirms they
 * left, the person proves who they are with two payments (PaymentProof), the
 * old address is told twice, 14 days pass, and a platform admin finishes it.
 * The person can stop it by signing in. Any step missing: nothing moves.
 *
 * An address that already has an account gives the same answer, the same row
 * and the same wait; only that address's own inbox is told.
 *
 * Every email goes after the page is sent (defer): how long the page took says
 * nothing. Locks the login first, then the change.
 */
class SignInEmailChanges
{
    public const LINK_MINUTES = 60;

    /** The link in a move by Local Goods: time to find two payments. */
    public const PROOF_DAYS = 14;

    public const WAIT_DAYS = 14;

    /** A move by Local Goods that isn't finished by then is over. */
    public const MAX_DAYS = 60;

    public const TRIES = 3;

    /** Three wrong answers block a new move this long. Rows are kept at least as long (sign-in-email-changes:purge). */
    public const BLOCK_DAYS = 30;

    /** The same words whether or not the address has an account. */
    public const SENT = 'If that address can be used, we\'ve emailed it a link. Open it within an hour, in a browser where you\'re logged in here. Nothing changes until you do.';

    public const SAME = 'That\'s the address you already use here.';

    public const CANT_USE = 'That address can\'t be used. Try another one.';

    public const NOT_VALID = 'That link doesn\'t work any more, or it\'s for another account. Ask for a new one.';

    public const NO_WALLET = 'No employee wallet uses that sign-in address.';

    public const NOT_LEFT = 'This person isn\'t marked as left. If they still work there, their work mailbox can reset the password, or HR can help.';

    public const NO_ACCESS = 'HR removed this person\'s access, so moving the sign-in wouldn\'t open the wallet. HR has to invite them again first.';

    public const TOO_FEW_PAYMENTS = 'This person has fewer than two payments that can prove who they are, so the sign-in can\'t be moved. Nothing changed, and their credits stay safe in the wallet. Their current password still opens it.';

    public const HAS_PERSONAL = 'This person confirmed a personal email, so they don\'t need this: "Forgot password?" sends a link there. Don\'t tell whoever wrote to you that this address exists; say to try "Forgot password?" with their own email.';

    public const ALREADY_OPEN = 'A move for this person is already open.';

    public const STOPPED_LATELY = 'A move for this person was stopped after three wrong answers in the last 30 days. It can\'t start again yet. Their credits stay safe.';

    public const NOT_READY = 'This move isn\'t ready. Nothing was changed.';

    public const NOT_OPEN = 'That move is already finished, stopped or out of time. Nothing was changed.';

    public function __construct(private Outbox $outbox, private PaymentProof $proof, private UserSessions $sessions) {}

    /** Employees with their own password. Never a shared demo login, a judge, a platform admin (admin:change-email) or a sandbox. */
    public static function mayUse(?User $user): bool
    {
        return $user !== null && EmailDelivery::active() && self::mayHave($user);
    }

    private static function mayHave(User $user): bool
    {
        return ! $user->isReadOnly() && ! $user->isRevoked() && ! DemoLogins::isSharedLogin($user) && ! DemoLogins::passwordSetByDeploy($user)
            && ! $user->isPlatformAdmin() && $user->employee()->exists();
    }

    public static function openFor(User $user): ?Change
    {
        return Change::where('open_user_id', $user->id)->open()->first();
    }

    /**
     * The person asks, signed in; the controller has checked their password.
     *
     * @return bool true when it is done at once: moving to a personal email they already confirmed
     */
    public function ask(User $user, string $kind, string $email, Request $request): bool
    {
        $email = $this->plain($email);
        if ($email === strtolower($user->email) || ($kind === Change::PERSONAL && $email === SignInEmail::personal($user))) {
            throw new InvalidArgumentException(self::SAME);
        }
        $token = Str::random(48);
        $change = $this->open($user, ['kind' => $kind, 'new_email' => $email, 'token_hash' => self::hash($token),
            'expires_at' => now()->addMinutes(self::LINK_MINUTES), 'requested_by_user_id' => $user->id]);

        if ($kind === Change::MOVE && $email === SignInEmail::personal($user)) {
            $this->finish($user, $change->id);
            $this->sessions->endOthers($user->refresh(), $request);

            return true;
        }
        $this->sendLink($change, $token, $user);

        return false;
    }

    /** The link was opened by the signed-in login it is for. */
    public function confirm(User $user, string $link, Request $request): Change
    {
        $change = $this->forLink($link);
        if ($change === null || $change->isByLocalGoods() || $change->user_id !== $user->id) {
            throw new InvalidArgumentException(self::NOT_VALID);
        }
        $done = $this->finish($user, $change->id);
        if ($done->kind === Change::MOVE) {
            $this->sessions->endOthers($user->refresh(), $request);
        }

        return $done;
    }

    /** Local Goods starts a move for someone who left, can't sign in and wrote to us. */
    public function start(User $admin, string $signInEmail, string $newEmail): Change
    {
        $user = User::where('email', strtolower(trim($signInEmail)))->first();
        $wallet = $user === null || ! self::mayHave($user) ? null : $user->employee;
        $newEmail = $this->plain($newEmail);
        match (true) {
            $wallet === null => throw new InvalidArgumentException(self::NO_WALLET),
            $newEmail === strtolower($user->email) => throw new InvalidArgumentException(self::SAME),
            ! $wallet->hasLeft() => throw new InvalidArgumentException(self::NOT_LEFT),
            SignInEmail::personal($user) !== null => throw new InvalidArgumentException(self::HAS_PERSONAL),
            $wallet->isCutOff() => throw new InvalidArgumentException(self::NO_ACCESS),
            Change::where('user_id', $user->id)->byLocalGoods()->open()->exists() => throw new InvalidArgumentException(self::ALREADY_OPEN),
            // Wrong answers add up over moves, so starting again gives no new tries.
            ($wrong = (int) Change::where('user_id', $user->id)->byLocalGoods()->where('updated_at', '>', now()->subDays(self::BLOCK_DAYS))->max('failed_proofs')) >= self::TRIES => throw new InvalidArgumentException(self::STOPPED_LATELY),
            ! $this->proof->isPossible($wallet) => throw new InvalidArgumentException(self::TOO_FEW_PAYMENTS),
            default => null,
        };

        $token = Str::random(48);
        $change = $this->open($user, ['kind' => Change::BY_LOCAL_GOODS, 'new_email' => $newEmail, 'token_hash' => self::hash($token),
            'expires_at' => now()->addDays(self::PROOF_DAYS), 'requested_by_user_id' => $admin->id, 'failed_proofs' => $wrong],
            fn (Change $made) => AuditLog::record(AuditAction::SignInMove, $admin, $made, ['step' => 'started']));
        $this->tellOldAddress($user, SignInNoticeEmail::ASKED);
        $this->sendLink($change, $token, $user);

        return $change;
    }

    /** HR says this person worked there and left. They are told nothing about the new address, the payments or the wallet. */
    public function hrConfirms(Change $change, User $hr): void
    {
        $this->step($change, function (Change $row) use ($hr) {
            if ($row->user_id === $hr->id) {
                throw new InvalidArgumentException('Another HR admin has to confirm this.');
            }
            if ($row->hr_confirmed_at === null) {
                $row->forceFill(['hr_confirmed_by_user_id' => $hr->id, 'hr_confirmed_at' => now()])->save();
                AuditLog::record(AuditAction::SignInMove, $hr, $row, ['step' => 'hr-confirmed']);
            }
        });
        defer(fn () => $this->startWait($change->id));
    }

    /**
     * The person's two payments, typed on the page the link opens. Right or
     * wrong is all anyone is told; the answers are never saved or logged.
     *
     * @param  list<array{shop: int, day: string, cents: int}>  $answers
     * @return bool right
     */
    public function prove(Change $change, array $answers): bool
    {
        $right = $this->step($change, function (Change $row) use ($answers) {
            if ($row->proved_at !== null) {
                return true;
            }
            if ($this->proof->matches(Employee::where('user_id', $row->user_id)->firstOrFail(), $answers)) {
                $row->forceFill(['proof' => PaymentProof::KIND, 'proved_at' => now()])->save();

                return true;
            }
            $row->forceFill(['failed_proofs' => $row->failed_proofs + 1])->save();
            if ($row->failed_proofs >= self::TRIES) {
                $this->close($row);
            }

            return false;
        });
        if ($right) {
            defer(fn () => $this->startWait($change->id));
        }

        return $right;
    }

    /**
     * Once HR confirmed and the person proved who they are: tell the old
     * address, and only if that email went, start the 14 days. Pressed again
     * by an admin if it didn't go.
     */
    public function startWait(int $id): bool
    {
        $change = Change::find($id);
        if ($change === null || ! $change->isOpen() || $change->hr_confirmed_at === null || $change->proved_at === null || $change->waits_until !== null) {
            return $change?->waits_until !== null;
        }
        $until = now()->addDays(self::WAIT_DAYS);
        $user = $change->user;
        if ($this->outbox->send(new SignInNoticeEmail(SignInNoticeEmail::WAITING, self::day($until)), $user->email, $user) !== EmailSendStatus::Sent) {
            return false;
        }

        return Change::whereKey($id)->whereNull('waits_until')->whereNull('cancelled_at')->update(['notified_at' => now(), 'waits_until' => $until]) === 1;
    }

    /** A platform admin, after the wait. The person then chooses a password from the new address. */
    public function complete(Change $change, User $admin): void
    {
        if (! $change->fresh()?->isReady()) {
            throw new InvalidArgumentException(self::NOT_READY);
        }
        $wallet = Employee::where('user_id', $change->user_id)->first();
        if ($wallet === null || ! $wallet->hasLeft() || $wallet->isCutOff()) {
            throw new InvalidArgumentException(self::NOT_READY);
        }
        $this->finish($change->user, $change->id, fn (Change $row) => AuditLog::record(AuditAction::SignInMove, $admin, $row, ['step' => 'finished']), byLocalGoods: true);
        $user = $change->user()->firstOrFail();
        $this->sessions->endAll($user);
        defer(fn () => $this->outbox->send(new SignInMovedEmail, $user->email, $user));
    }

    /** The person, signed in; HR ("that's not right"); or a platform admin. Nothing moves. */
    public function stop(Change $change, User $by): void
    {
        $this->step($change, function (Change $row) use ($by) {
            $this->close($row, $by);
            if ($row->isByLocalGoods()) {
                AuditLog::record(AuditAction::SignInMove, $by, $row, ['step' => 'stopped']);
            }
        });
    }

    /** "They're back": the reason for a move by Local Goods is gone. Inside EmployeeLeaving's transaction. */
    public static function endForReturn(User $user): void
    {
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        Change::where('user_id', $user->id)->byLocalGoods()->open()->lockForUpdate()->get()
            ->each(fn (Change $row) => $row->forceFill(['open_user_id' => null, 'token_hash' => null, 'cancelled_at' => now()])->save());
    }

    /** The open change a link points at, or null for every kind of miss. */
    public function forLink(string $link): ?Change
    {
        if (preg_match('/^(\d{1,12})\.([A-Za-z0-9]{48})$/', Str::afterLast(trim($link), '#'), $parts) !== 1) {
            return null;
        }
        $change = Change::find((int) $parts[1]);

        return $change !== null && $change->token_hash !== null && hash_equals($change->token_hash, self::hash($parts[2])) && $change->isOpen() ? $change : null;
    }

    /** A new row, open; the login's earlier open one is closed. */
    private function open(User $user, array $values, ?callable $whenMade = null): Change
    {
        return DB::transaction(function () use ($user, $values, $whenMade) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            Change::where('open_user_id', $user->id)->lockForUpdate()->get()->each(fn (Change $old) => $this->close($old, $user));
            $made = Change::create(['user_id' => $user->id, 'open_user_id' => $user->id] + $values);
            $whenMade && $whenMade($made);

            return $made;
        });
    }

    /** @return mixed what $do returns, with the login and the change locked and the change still open */
    private function step(Change $change, callable $do): mixed
    {
        return DB::transaction(function () use ($change, $do) {
            User::whereKey($change->user_id)->lockForUpdate()->firstOrFail();
            $row = Change::whereKey($change->id)->lockForUpdate()->first();
            if ($row === null || ! $row->isOpen()) {
                throw new InvalidArgumentException(self::NOT_OPEN);
            }

            return $do($row);
        });
    }

    private function close(Change $row, ?User $by = null): void
    {
        $row->forceFill(['open_user_id' => null, 'token_hash' => null, 'cancelled_at' => now(), 'cancelled_by_user_id' => $by?->id])->save();
    }

    /** Writes the new address on the login. */
    private function finish(User $user, int $changeId, ?callable $record = null, bool $byLocalGoods = false): Change
    {
        try {
            $done = DB::transaction(function () use ($user, $changeId, $record, $byLocalGoods) {
                $login = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $row = Change::whereKey($changeId)->lockForUpdate()->firstOrFail();
                // The new address goes only on the login the change was asked for, whatever a caller passes.
                if ($row->user_id !== $login->id || ! $row->isOpen() || $row->isByLocalGoods() !== $byLocalGoods) {
                    throw new InvalidArgumentException(self::NOT_VALID);
                }
                if (self::isTaken($row->new_email, $login)) {
                    throw new InvalidArgumentException(self::CANT_USE);
                }
                $old = $login->email;
                $tell = array_unique(array_filter([$old, SignInEmail::personal($login)]));
                SignInEmail::forgetResetLinks($login);
                $login->forceFill(['personal_email' => $row->new_email, 'personal_email_confirmed_at' => now()]);
                if ($row->kind !== Change::PERSONAL) {
                    // Their own address now, so leaving a job never distrusts it (SignInEmail::isTheirOwn).
                    $login->forceFill(['email' => $row->new_email, 'email_verified_at' => now(), 'sign_in_email_untrusted_at' => null]);
                    foreach (EmailOptOuts::optedOutFor($old) as $category) {
                        EmailOptOuts::stop($row->new_email, $category);
                    }
                }
                $login->save();
                $row->forceFill(['open_user_id' => null, 'token_hash' => null, 'completed_at' => now()])->save();
                $record && $record($row);
                if (! $byLocalGoods && $login->isStaff()) {
                    AuditLog::record(AuditAction::SignInEmailChanged, $login, $login, ['kind' => $row->kind]);
                }

                return [$row, $tell];
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException(self::CANT_USE);
        }
        [$row, $tell] = $done;
        $what = $row->kind === Change::PERSONAL ? SignInNoticeEmail::CHANGED : SignInNoticeEmail::MOVED;
        // Every address they had before, except the one that was just confirmed.
        foreach (array_diff($tell, [$row->new_email]) as $address) {
            defer(fn () => $this->outbox->send(new SignInNoticeEmail($what), $address, $user->fresh()));
        }

        return $row;
    }

    private function sendLink(Change $change, string $token, User $user): void
    {
        $email = $change->new_email;
        $mail = self::isTaken($email, $user) ? new AddressInUseEmail : new ConfirmSignInEmail(
            route($change->isByLocalGoods() ? 'sign-in-move' : 'sign-in-email.confirm').'#'.$change->id.'.'.$token, $change->kind);
        defer(fn () => $this->outbox->send($mail, $email, $user));
    }

    private function tellOldAddress(User $user, string $what): void
    {
        defer(fn () => $this->outbox->send(new SignInNoticeEmail($what), $user->email, $user));
    }

    private static function isTaken(string $email, User $for): bool
    {
        return User::whereKeyNot($for->id)->where(fn ($q) => $q->where('email', $email)->orWhere('personal_email', $email))->exists();
    }

    private function plain(string $email): string
    {
        $email = strtolower(trim($email));
        if (DemoMailGuard::isBlocked($email) || DemoLogins::isSharedEmail($email)) {
            throw new InvalidArgumentException(self::CANT_USE);
        }

        return $email;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function day($at): string
    {
        return $at->copy()->timezone('America/New_York')->format('F j, Y');
    }
}
