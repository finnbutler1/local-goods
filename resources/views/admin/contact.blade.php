@php
    use Illuminate\Support\Str;
    $tab = 'inline-flex min-h-11 items-center rounded-lg px-3 font-semibold underline-offset-4 hover:underline';
@endphp

<x-app-shell title="Contact Messages" active="contact" context="Local Goods platform">
<div class="admin-desk space-y-10">
    <header>
        <x-station-sign as="p">Platform admin</x-station-sign>
        <h1 class="page-title">Contact Messages</h1>
        <p class="page-lede">
            Messages sent from the public Contact page, newest first.
            @if ($emailOn)
                Reply below: it is emailed from Local Goods ({{ config('mail.from.address') }}), their answers go to {{ config('mail.local_goods_reply_to') }}, and the reply is kept with the message.
            @else
                Nothing is emailed: reply from your own mailbox.
            @endif
            Messages older than {{ config('localgoods.contact_retention_months') }} months are deleted automatically every day (<code>contact:purge</code>).
        </p>
    </header>

    <section aria-labelledby="contact-list-heading">
        <h2 id="contact-list-heading" class="text-2xl font-semibold text-primary">
            {{ $unreadOnly ? 'Unread messages' : 'All messages' }}
            <span class="text-base font-normal text-muted">({{ $unreadCount }} unread)</span>
        </h2>
        <nav aria-label="Show" class="mt-3 flex flex-wrap gap-2">
            <a href="{{ route('admin.contact.index') }}" class="{{ $tab }} {{ $unreadOnly ? 'text-primary' : 'bg-band text-ink' }}" @unless ($unreadOnly) aria-current="page" @endunless>All</a>
            <a href="{{ route('admin.contact.index', ['show' => 'unread']) }}" class="{{ $tab }} {{ $unreadOnly ? 'bg-band text-ink' : 'text-primary' }}" @if ($unreadOnly) aria-current="page" @endif>Unread only</a>
        </nav>

        @if ($messages->isEmpty())
            <x-empty-state class="mt-6">{{ $unreadOnly ? 'No unread messages.' : 'No messages yet. They appear here when someone uses the Contact page.' }}</x-empty-state>
        @else
            <ul class="mt-6 space-y-3">
                @foreach ($messages as $message)
                    <x-card as="li" id="contact-message-{{ $message->id }}" data-contact-message="{{ $message->id }}" @class(['scroll-mt-24 border-l-4', 'border-l-accent' => ! $message->isRead(), 'border-l-line' => $message->isRead()])>
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-center gap-2 font-semibold">
                                {{ $message->name }}
                                <x-badge>{{ $message->sender_type->shortLabel() }}</x-badge>
                                @unless ($message->isRead())<x-badge tone="accent">Unread</x-badge>@endunless
                            </p>
                            <p class="text-sm text-muted">
                                <a href="mailto:{{ $message->email }}" class="text-primary underline underline-offset-4"><x-breakable :value="$message->email" /></a>
                                @if (filled($message->organisation)) · {{ $message->organisation }} @endif
                                · {{ $message->created_at->setTimezone('America/New_York')->format('M j, Y, g:i A') }}
                            </p>
                            @if ($message->campaignSummary())
                                <p class="text-sm text-muted">Came from: <span class="wrap-anywhere-safe">{{ $message->campaignSummary() }}</span></p>
                            @endif
                        </div>
                        <p class="mt-3 whitespace-pre-line wrap-anywhere-safe">{{ $message->message }}</p>

                        @if ($message->replies->isNotEmpty())
                            <div class="mt-4 space-y-3 border-t border-line/70 pt-4" data-contact-replies>
                                <h3 class="text-sm font-semibold">Replies</h3>
                                @foreach ($message->replies as $reply)
                                    <div class="rounded-xl bg-band px-3 py-2" data-contact-reply="{{ $reply->id }}">
                                        <p class="text-sm text-muted">
                                            {{ $reply->repliedBy ? \App\Models\User::initialsOf($reply->repliedBy->name) : 'Removed account' }}
                                            · {{ $reply->created_at->setTimezone('America/New_York')->format('M j, Y, g:i A') }}
                                            · {{ $reply->status->label() }}
                                        </p>
                                        <p class="mt-1 whitespace-pre-line wrap-anywhere-safe">{{ $reply->body }}</p>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        @if ($emailOn)
                            @php
                                $replyConfirm = \App\Support\Confirmations::replyToContact($message);
                                $bag = 'reply-'.$message->id;
                            @endphp
                            <form method="POST" action="{{ route('admin.contact.reply', $message) }}" data-busy="Sending…" id="{{ $replyConfirm->formId() }}" class="print-hide mt-4 space-y-3 border-t border-line/70 pt-4">
                                @csrf
                                <x-request-key action="contact-reply" />
                                <x-error-summary :fields="['body' => ['Reply', 'reply-body-'.$message->id]]" :bag="$bag" />
                                <x-field name="body" id="reply-body-{{ $message->id }}" label="Reply to {{ Str::limit($message->name, 40) }}" :error="$errors->getBag($bag)->first('body') ?: null" hint="10 to 5,000 characters. Emailed at once and kept with this message.">
                                    <textarea id="reply-body-{{ $message->id }}" name="body" rows="4" maxlength="5000" required class="block w-full rounded-xl border-2 border-muted bg-surface px-3 py-2">{{ $errors->getBag($bag)->any() ? old('body') : '' }}</textarea>
                                </x-field>
                                <x-button type="submit" size="sm" data-confirm="{{ $replyConfirm->dialogId() }}">Send reply<span class="sr-only"> to {{ Str::limit($message->name, 40) }}</span></x-button>
                            </form>
                            <x-confirm :confirmation="$replyConfirm" />
                        @endif

                        <form method="POST" action="{{ route('admin.contact.update', $message) }}" data-busy="Saving…" class="mt-4 border-t border-line/70 pt-4">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="read" value="{{ $message->isRead() ? 0 : 1 }}">
                            <x-button type="submit" size="sm" variant="secondary">
                                {{ $message->isRead() ? 'Mark unread' : 'Mark read' }}<span class="sr-only">: message from {{ Str::limit($message->name, 40) }}</span>
                            </x-button>
                        </form>
                    </x-card>
                @endforeach
            </ul>
        @endif
    </section>
</div>
</x-app-shell>
