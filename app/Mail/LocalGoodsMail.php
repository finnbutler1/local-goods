<?php

namespace App\Mail;

use App\Enums\EmailType;
use App\Services\Email\EmailOptOuts;
use App\Support\HonestyLabels;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Every Local Goods email (ADR 0047 step 10): plain text plus simple HTML
 * (resources/views/mail), no images, tracking pixels or redirected links,
 * sent only through App\Services\Email\Outbox. Optional email carries a
 * one-click unsubscribe link (and the List-Unsubscribe headers) that names
 * a hash of the address, never the address.
 */
abstract class LocalGoodsMail extends Mailable
{
    public ?string $unsubscribeUrl = null;

    /** False: not one link, for a mailbox an old employer may read (ADR 0061). */
    public bool $links = true;

    abstract public function type(): EmailType;

    abstract protected function subjectLine(): string;

    /** "mail.test" renders mail/test.blade.php (HTML) and mail/test-text.blade.php (plain text). */
    abstract protected function viewName(): string;

    /** Set by Outbox just before sending. */
    public function forRecipient(string $email): static
    {
        if (($category = $this->type()->category()) !== null) {
            $this->unsubscribeUrl = EmailOptOuts::unsubscribeUrl($category, $email);
        }

        return $this;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine(),
            replyTo: [new Address((string) config('mail.local_goods_reply_to'), 'Local Goods')],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: $this->viewName(),
            text: $this->viewName().'-text',
            with: [
                'subjectLine' => $this->subjectLine(),
                'footerLine' => HonestyLabels::realLine(),
                'category' => $this->type()->category(),
                'links' => $this->links,
            ],
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->unsubscribeUrl === null ? [] : [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
