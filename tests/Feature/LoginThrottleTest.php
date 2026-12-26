<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Attributes\OnlyOnMysql;
use Tests\TestCase;

/**
 * Sign-in tries are counted per account and per IP address, and both
 * limits apply (Fortify advisory PKSA-z1cq-bhzt-f8td).
 *
 * Every way of typing an email that the database takes for the same account
 * shares that account's count: another case, spaces around it, or a
 * character the MySQL collation ignores (a zero-width space, a control
 * character). The account count clears within a minute, so a stranger can
 * only hold a real account up briefly.
 */
class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'fake-example-correct-password';

    private const EMAIL = 'sam.example@inbox.test';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email' => self::EMAIL, 'password' => bcrypt(self::PASSWORD)]);
    }

    public function test_case_and_spaces_share_the_accounts_count(): void
    {
        $disguises = ['SAM.EXAMPLE@INBOX.TEST', '  sam.example@inbox.test  ', "\tSam.Example@Inbox.Test ", 'sam.example@inbox.test', ' SAM.example@inbox.TEST'];

        $this->assertAccountCountShared($disguises);
    }

    public function test_an_invisible_character_never_gets_a_fresh_count_for_the_account(): void
    {
        // A zero-width space inside the address (at either end, Laravel trims it off).
        $disguised = "sam.ex\u{200B}ample@inbox.test";

        if ($this->findsTheAccount($disguised)) {
            // MySQL: the collation ignores it, so it is the same account and shares its count.
            $this->assertAccountCountShared([$disguised, self::EMAIL, $disguised, $disguised, self::EMAIL]);
        } else {
            // SQLite compares exactly: it finds no account, so it can never sign in to this one.
            $this->login($disguised, self::PASSWORD)->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    #[OnlyOnMysql]
    public function test_characters_the_mysql_collation_ignores_share_the_accounts_count(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('The collation that ignores these characters is MySQL\'s; CI runs this in the MySQL job.');
        }

        // Each finds the same account in utf8mb4_unicode_ci (checked against MySQL 8.4).
        $disguises = ["sam.ex\u{200B}ample@inbox.test", "sam\u{2060}.example@inbox.test", "sam.example\u{FEFF}@inbox.test", "s\x01am.example@inbox.test", "sam.example@inbox\u{200D}.test"];
        foreach ($disguises as $disguised) {
            $this->assertTrue($this->findsTheAccount($disguised), json_encode($disguised).' should find the account on MySQL.');
        }

        $this->assertAccountCountShared($disguises);
    }

    public function test_the_account_count_applies_from_any_ip_address_and_clears_within_a_minute(): void
    {
        for ($i = 1; $i <= FortifyServiceProvider::LOGIN_TRIES_PER_ACCOUNT_PER_MINUTE; $i++) {
            $this->assertNotSame(429, $this->login(self::EMAIL, 'wrong', "198.51.100.{$i}")->getStatusCode());
        }

        // From a new address, with the right password: still held for now.
        $this->login(self::EMAIL, self::PASSWORD, '203.0.113.9')->assertStatus(429);
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->login(self::EMAIL, self::PASSWORD, '203.0.113.9')->assertRedirect();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_one_ip_address_is_limited_across_different_emails(): void
    {
        for ($i = 1; $i <= FortifyServiceProvider::LOGIN_TRIES_PER_IP_PER_MINUTE; $i++) {
            $this->assertNotSame(429, $this->login("nobody{$i}@inbox.test", 'wrong', '198.51.100.77')->getStatusCode(), "try {$i}");
        }

        $this->login('nobody-else@inbox.test', 'wrong', '198.51.100.77')->assertStatus(429);
        // Another address is not held up by it.
        $this->assertNotSame(429, $this->login('nobody-else@inbox.test', 'wrong', '198.51.100.78')->getStatusCode());
    }

    public function test_an_email_with_no_account_is_counted_too(): void
    {
        for ($i = 1; $i <= FortifyServiceProvider::LOGIN_TRIES_PER_ACCOUNT_PER_MINUTE; $i++) {
            $this->assertNotSame(429, $this->login(' No.Account@Inbox.Test ', 'wrong', "198.51.100.{$i}")->getStatusCode());
        }

        $this->login('no.account@inbox.test', 'wrong', '198.51.100.50')->assertStatus(429);
    }

    /** The first LOGIN_TRIES_PER_ACCOUNT tries (cycling through $emails, each from its own IP) go through; the next, even right, is refused. */
    private function assertAccountCountShared(array $emails): void
    {
        $limit = FortifyServiceProvider::LOGIN_TRIES_PER_ACCOUNT_PER_MINUTE;
        for ($i = 0; $i < $limit; $i++) {
            $email = $emails[$i % count($emails)];
            $status = $this->login($email, 'wrong', '198.51.100.'.($i + 1))->getStatusCode();
            $this->assertNotSame(429, $status, 'Try '.($i + 1).' with '.json_encode($email).' was refused.');
        }

        foreach ($emails as $n => $email) {
            $this->login($email, self::PASSWORD, '203.0.113.'.($n + 1))->assertStatus(429);
        }
        $this->assertGuest();
    }

    private function findsTheAccount(string $typed): bool
    {
        return User::where('email', Str::lower(trim($typed)))->value('id') === $this->user->id;
    }

    private function login(string $email, string $password, string $ip = '198.51.100.1'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => $email, 'password' => $password]);
    }
}
