<?php

namespace App\Http\Controllers\Admin;

use App\Enums\EmailSendStatus;
use App\Http\Controllers\Controller;
use App\Mail\ContactReplyEmail;
use App\Models\ContactMessage;
use App\Models\ContactReply;
use App\Services\Email\Outbox;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Support\Confirmations;
use App\Support\EmailDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform admin only: messages from the public Contact page, newest first,
 * with read/unread. With email on (ADR 0047 step 10) the admin can reply
 * from here: the reply is emailed through Outbox from Local Goods (Reply-To
 * hello@) and saved with the message (who, when, text, whether it went),
 * deleted with it. With email off the admin replies from their own mailbox.
 */
class ContactInboxController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('manage-contact-messages');

        $unreadOnly = $request->query('show') === 'unread';

        return view('admin.contact', [
            'emailOn' => EmailDelivery::active(),
            'messages' => ContactMessage::query()->with('replies.repliedBy')
                ->when($unreadOnly, fn ($q) => $q->unread())
                ->latest()->latest('id')
                ->get(),
            'unreadOnly' => $unreadOnly,
            'unreadCount' => ContactMessage::unread()->count(),
        ]);
    }

    public function update(Request $request, ContactMessage $contactMessage): RedirectResponse
    {
        Gate::authorize('manage-contact-messages');

        $read = $request->validate(['read' => ['required', 'boolean']])['read'];

        $contactMessage->forceFill(['read_at' => $read ? ($contactMessage->read_at ?? now()) : null])->save();

        return redirect()->to(url()->previous(route('admin.contact.index'))."#contact-message-{$contactMessage->id}")
            ->with('status', "Message #{$contactMessage->id} marked ".($read ? 'read' : 'unread').'.');
    }

    public function reply(Request $request, ContactMessage $contactMessage, Outbox $outbox, FormSubmissions $forms): Response
    {
        Gate::authorize('manage-contact-messages');
        $back = redirect()->to(route('admin.contact.index')."#contact-message-{$contactMessage->id}");
        if (! EmailDelivery::active()) {
            return $back->with('error', 'Email is off, so replies can\'t be sent from here. Reply from your own mailbox.');
        }
        $body = $request->validateWithBag('reply-'.$contactMessage->id, ['body' => ['required', 'string', 'min:10', 'max:5000']])['body'];

        if ($ask = Confirmations::replyToContact($contactMessage)->unconfirmed($request)) {
            return $ask;
        }

        return $forms->once($request, FormSubmissions::CONTACT_REPLY, ['message' => $contactMessage->id, 'body' => trim($body)],
            function (FormAttempt $attempt) use ($request, $contactMessage, $outbox, $body) {
                $this->sendReply($request, $contactMessage, $outbox, trim($body), $attempt);

                return null;
            });
    }

    /**
     * Saved first, as "not sent", then emailed: if the server stops in between,
     * the inbox says it wasn't sent, and no repeat ever emails it twice (ADR 0052).
     */
    private function sendReply(Request $request, ContactMessage $contactMessage, Outbox $outbox, string $body, FormAttempt $attempt): void
    {
        $reply = DB::transaction(function () use ($request, $contactMessage, $body, $attempt) {
            $reply = ContactReply::create([
                'contact_message_id' => $contactMessage->id, 'replied_by_user_id' => $request->user()->id,
                'body' => $body, 'status' => EmailSendStatus::Failed,
            ]);
            $contactMessage->forceFill(['read_at' => $contactMessage->read_at ?? now()])->save();
            $attempt->finish(['id' => $reply->id]);

            return $reply;
        });

        $status = $outbox->send(new ContactReplyEmail(
            name: $contactMessage->name,
            body: $body,
            wroteOn: $contactMessage->created_at->setTimezone('America/New_York')->format('F j, Y'),
        ), $contactMessage->email, null, 'contact_message:'.$contactMessage->id);

        $reply->update(['status' => $status]);
    }
}
