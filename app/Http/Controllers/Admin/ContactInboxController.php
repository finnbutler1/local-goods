<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Platform admin only: messages from the public Contact page, newest first,
 * with read/unread. Nothing here sends email or replies; the admin replies
 * from their own mailbox.
 */
class ContactInboxController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('manage-contact-messages');

        $unreadOnly = $request->query('show') === 'unread';

        return view('admin.contact', [
            'messages' => ContactMessage::query()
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
}
