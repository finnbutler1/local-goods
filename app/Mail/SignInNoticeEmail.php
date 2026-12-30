<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * To the old address, about a change to where someone signs in (ADR 0061;
 * essential). Their old employer may read it: no link, no new address, and
 * nothing about credits.
 */
class SignInNoticeEmail extends LocalGoodsMail
{
    /** A personal address was added or changed. */
    public const CHANGED = 'changed';

    /** The sign-in moved. */
    public const MOVED = 'moved';

    /** Someone asked Local Goods to move it. */
    public const ASKED = 'asked';

    /** Local Goods will move it once the wait is over. */
    public const WAITING = 'waiting';

    public bool $links = false;

    /** @var list<string> */
    public array $sentences;

    public function __construct(public string $what, public ?string $day = null)
    {
        $this->sentences = $this->words();
    }

    public function type(): EmailType
    {
        return EmailType::SignInNotice;
    }

    /** @return list<string> */
    private function words(): array
    {
        $stop = 'If this wasn\'t you, log in to Local Goods the way you usually do and press "Stop this" in your wallet.';

        return match ($this->what) {
            self::CHANGED => ['An email setting of your Local Goods account was changed, by someone who knows its password.', 'If this wasn\'t you, log in the way you usually do, change your password and log out all other devices.'],
            self::MOVED => ['This address no longer signs in to Local Goods. The account it opened now uses another address.', 'If this wasn\'t you, tell Local Goods through the contact page.'],
            self::ASKED => ['Someone asked Local Goods to move the sign-in of the account that uses this address. Nothing has moved. It can only move after your old employer confirms you left, the person proves who they are, and 14 days pass.', $stop],
            default => ["Local Goods plans to move the sign-in of the account that uses this address, on or after {$this->day}.", $stop],
        };
    }

    protected function subjectLine(): string
    {
        return match ($this->what) {
            self::CHANGED => 'An email setting of your account changed',
            self::MOVED => 'Your Local Goods sign-in moved',
            default => 'Someone asked to move your Local Goods sign-in',
        };
    }

    protected function viewName(): string
    {
        return 'mail.sign-in-notice';
    }
}
