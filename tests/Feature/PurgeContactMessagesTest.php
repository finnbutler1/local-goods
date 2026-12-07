<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** contact:purge deletes Contact page messages older than 12 months, and prints a count only. */
class PurgeContactMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function messageFrom(string $when, string $name): ContactMessage
    {
        $message = ContactMessage::create(['name' => $name, 'email' => 'x@example.com', 'sender_type' => 'other', 'message' => 'A fake message.']);
        $message->forceFill(['created_at' => $when])->save();

        return $message;
    }

    public function test_it_deletes_only_messages_older_than_twelve_months(): void
    {
        $this->travelTo('2027-12-08 12:00:00');
        $this->messageFrom('2026-12-01 12:00:00', 'Old Sender');
        $kept = $this->messageFrom('2026-12-09 12:00:00', 'Recent Sender');

        $this->artisan('contact:purge', ['--dry-run' => true])
            ->expectsOutput('Would delete 1 contact message(s) older than 12 months.')
            ->doesntExpectOutputToContain('Old Sender')
            ->assertSuccessful();
        $this->assertSame(2, ContactMessage::count());

        $this->artisan('contact:purge')->expectsOutput('Deleted 1 contact message(s) older than 12 months.')->assertSuccessful();
        $this->assertSame([$kept->id], ContactMessage::pluck('id')->all());
    }
}
