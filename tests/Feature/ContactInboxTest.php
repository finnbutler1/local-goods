<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\ContactMessage;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * The Contact Messages inbox (/admin/contact) is the platform admin's alone:
 * newest first, read/unread, an unread count on admin Home. Every other role,
 * judges (named or on the public link) and guests are refused.
 */
class ContactInboxTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    private function message(array $attributes = []): ContactMessage
    {
        return ContactMessage::create($attributes + [
            'name' => 'Riley Example', 'email' => 'riley@example.com', 'sender_type' => 'merchant',
            'message' => 'A fake message for this test.',
        ]);
    }

    public function test_the_platform_admin_sees_messages_newest_first_with_unread_marked(): void
    {
        $old = $this->message(['name' => 'Older Sender']);
        $old->forceFill(['created_at' => now()->subDay(), 'read_at' => now()])->save();
        $this->message(['name' => 'Newer Sender', 'utm_source' => 'flyer', 'utm_campaign' => 'launch']);

        $html = $this->actingAs(User::factory()->role(Role::PlatformAdmin)->create())
            ->get(route('admin.contact.index'))->assertOk()
            ->assertSee('<title>Contact Messages · Local Goods</title>', false)
            ->assertSee('(1 unread)')
            ->assertSee('source: flyer · campaign: launch')
            ->getContent();

        $this->assertLessThan(strpos($html, 'Older Sender'), strpos($html, 'Newer Sender'));
        $this->assertSame(1, substr_count($html, '>Unread</span>'));
    }

    public function test_mark_read_and_unread(): void
    {
        $message = $this->message();
        $this->actingAs(User::factory()->role(Role::PlatformAdmin)->create());

        $this->patch(route('admin.contact.update', $message), ['read' => 1])->assertRedirect()
            ->assertSessionHas('status', "Message #{$message->id} marked read.");
        $this->assertNotNull($message->fresh()->read_at);

        $this->get(route('admin.contact.index', ['show' => 'unread']))->assertOk()->assertSee('No unread messages.');

        $this->patch(route('admin.contact.update', $message), ['read' => 0]);
        $this->assertNull($message->fresh()->read_at);
    }

    public function test_admin_home_shows_the_unread_count_to_the_platform_admin_only(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->message();
        $this->message();
        $this->message()->forceFill(['read_at' => now()])->save();

        $this->actingAs(User::factory()->role(Role::PlatformAdmin)->create())->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-home-card="contact"', false)
            ->assertSee('2 unread messages from the Contact page.');

        $bidAdmin = User::factory()->role(Role::BidAdmin)->create();
        $this->giveMembership($bidAdmin);
        $this->actingAs($bidAdmin)->get(route('bid-admin.home'))->assertOk()
            ->assertDontSee('data-home-card="contact"', false);
    }

    public function test_nobody_else_can_open_the_inbox_or_change_a_message(): void
    {
        $this->seed(DatabaseSeeder::class);
        $message = $this->message(['name' => 'Hidden Sender']);

        $people = [
            'BID admin' => User::factory()->role(Role::BidAdmin)->create(),
            'employer' => User::factory()->role(Role::EmployerAdmin)->create(),
            'employee' => User::factory()->role(Role::Employee)->create(),
            'merchant' => User::factory()->role(Role::Merchant)->create(),
            'named judge' => User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::ContestJudge]),
            'public judge' => User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::Public]),
        ];

        foreach ($people as $who => $user) {
            $index = $this->actingAs($user)->get(route('admin.contact.index'));
            $this->assertContains($index->status(), [302, 403], "{$who} opened the inbox");
            $this->assertStringNotContainsString('Hidden Sender', (string) $index->getContent());

            $this->actingAs($user)->patch(route('admin.contact.update', $message), ['read' => 1]);
            $this->assertNull($message->fresh()->read_at, "{$who} changed a message");
        }

        auth()->logout();
        $this->get(route('admin.contact.index'))->assertRedirect(route('login'));
    }
}
