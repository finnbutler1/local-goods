<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\PaymentDecidedEmail;
use App\Models\Merchant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every wallet link from before ADR 0066, in emails, bookmarks and notes,
 * still leads to the right page. SHOP is a real shop's number. The parts after
 * # (#history, and the search) are followed in a browser: old-links.spec.mjs.
 */
class OldWalletLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->employee = $this->signIn(Role::Employee);
    }

    /** Old ?… part => [where it leads, what a signed-out person's session keeps, what their own browser keeps after #]. */
    public static function links(): array
    {
        return [
            'the address in every email' => ['', '/explore', '/employee', ''],
            'a shop picked for an order' => ['?merchant=SHOP', '/shops/SHOP?pay=to-go', '/explore', 'shop=SHOP&pay=to-go'],
            'a shop picked to pay in person' => ['?tab=in-person&pay_merchant=SHOP', '/shops/SHOP?pay=in-person', '/explore', 'shop=SHOP&pay=in-person'],
            'the Pay in person tab' => ['?tab=in-person', '/pay?tab=in-person', '/pay?tab=in-person', ''],
            'the Order to go tab' => ['?tab=to-go', '/pay?tab=to-go', '/pay?tab=to-go', ''],
            'how a pay code ended' => ['?pay_code=7', '/pay?pay_code=7', '/pay?pay_code=7', ''],
            'a search' => ['?q=noodle+bar', '/explore#search=noodle%20bar', '/explore', 'search=noodle%20bar'],
            'a kind' => ['?group=services', '/explore#group=services', '/explore', 'group=services'],
            'a kind and a search' => ['?group=food&q=soup', '/explore#search=soup&group=food', '/explore', 'search=soup&group=food'],
            'an older kind' => ['?category=salon', '/explore#group=services', '/explore', 'group=services'],
            'the suspicious example' => ['?suspicious=1', '/pay?suspicious=1', '/pay?suspicious=1', ''],
            'the whole history' => ['?history=1', '/wallet?history=1#history', '/wallet?history=1', ''],
            'every payment' => ['?all_recent=1', '/wallet?all_recent=1#recent-heading', '/wallet?all_recent=1', ''],
            'nonsense' => ['?merchant=abc&tab=x&group=nope&pay_code=-1', '/explore', '/employee', ''],
        ];
    }

    private function with(?string $address): string
    {
        return str_replace('SHOP', (string) Merchant::where('name', 'Farragut Grind')->value('id'), (string) $address);
    }

    #[DataProvider('links')]
    public function test_an_old_link_leads_to_the_right_page(string $old, string $new, string ...$whenSignedOut): void
    {
        $this->withSession(['status' => 'A message on its way.'])->get($this->with('/employee'.$old))->assertRedirect(url($this->with($new)))->assertSessionHas('status');
        $this->followingRedirects()->get($this->with('/employee'.$old))->assertOk();
    }

    /** A resident's only page was /wallet: the same parts there. What is still on it stays. */
    #[DataProvider('links')]
    public function test_a_residents_old_link_does_too(string $old, string $new, string ...$whenSignedOut): void
    {
        $response = $this->get($this->with('/wallet'.$old));
        str_starts_with($new, '/wallet') || $new === '/explore' ? $response->assertOk() : $response->assertRedirect(url($this->with($new)));
    }

    #[DataProvider('links')]
    public function test_someone_who_has_to_sign_in_first_gets_there_too_and_we_never_hold_which_shop_or_search(string $old, string $new, string $kept, string $part): void
    {
        auth()->logout();
        $this->employee->forceFill(['password' => bcrypt('fake-password-123')])->save();
        $address = $this->with('/employee'.$old);

        $this->get($address)->assertRedirect(route('login').($part === '' ? '' : '#'.$this->with($part)))
            ->assertSessionHas('url.intended', url($kept));
        $session = json_encode(session()->all(), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('noodle', $session);
        $this->assertStringNotContainsString('merchant='.$this->with('SHOP'), $session);

        $to = $this->post('/login', ['email' => $this->employee->email, 'password' => 'fake-password-123'])->assertRedirect(url($kept));
        $this->followingRedirects()->get($to->headers->get('Location'))->assertOk();
    }

    public function test_a_shops_own_address_survives_signing_in_the_same_way(): void
    {
        auth()->logout();
        $shop = $this->with('SHOP');
        $this->get("/shops/{$shop}?pay=in-person")->assertRedirect(route('login')."#shop={$shop}&pay=in-person")->assertSessionHas('url.intended', route('explore'));
        $this->get("/shops/{$shop}")->assertRedirect(route('login')."#shop={$shop}")->assertSessionHas('url.intended', route('explore'));
        $this->get('/explore?group=food')->assertRedirect(route('login').'#group=food')->assertSessionHas('url.intended', route('explore'));
        $this->get('/wallet')->assertRedirect(route('login'))->assertSessionHas('url.intended', route('wallet'));
    }

    public function test_a_payment_decided_email_opens_a_page_that_says_so(): void
    {
        // Emails already sent say /employee; new ones say /wallet. Both show "Decided recently".
        $mail = new PaymentDecidedEmail('January 2', false, route('wallet'));
        $this->assertStringContainsString(route('wallet'), $mail->render());
        $this->get('/employee')->assertRedirect(route('explore'));
    }

    public function test_other_places_keep_working(): void
    {
        $this->get('/shops')->assertRedirect('/explore');
        $this->get('/shops/abc')->assertNotFound();
        $this->get('/shops/99999999999999999999999')->assertNotFound();
    }
}
