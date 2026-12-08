<?php

namespace Tests\Unit;

use App\Support\Confirmation;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class ConfirmationTest extends TestCase
{
    public function test_only_the_exact_key_confirms(): void
    {
        $c = new Confirmation('cancel-purchase', 'T', 'S', 'Cancel purchase', 7);

        $this->assertTrue($c->isConfirmedBy(Request::create('/x', 'POST', ['confirmed' => 'cancel-purchase'])));
        foreach ([[], ['confirmed' => '1'], ['confirmed' => 'reset-demo'], ['confirmed' => ['cancel-purchase']]] as $data) {
            $this->assertFalse($c->isConfirmedBy(Request::create('/x', 'POST', $data)));
        }
        $this->assertSame('confirm-cancel-purchase-7', $c->dialogId());
        $this->assertSame('confirm-cancel-purchase-7-form', $c->formId());
    }

    public function test_the_page_sends_fields_again_but_never_tokens_passwords_codes_or_secrets(): void
    {
        $fields = Confirmation::repostable([
            '_token' => 'fake-csrf', 'confirmed' => 'x', 'reason' => 'Looks wrong.', 'denial' => 'no_purchase',
            'items' => ['3' => '2', '9' => '0'], 'flag' => true,
            'password' => 'p', 'Password_Confirmation' => 'p', 'current_password' => 'p', 'code' => '123456',
            'recovery_code' => 'r', 'token' => 't', 'stripe_secret' => 's', 'apiToken' => 't',
            'nested' => ['reset_token' => 't', 'NewPassword' => 'p', 'note' => 'kept'], 'empty' => [],
        ]);

        $this->assertSame([
            'reason' => 'Looks wrong.', 'denial' => 'no_purchase', 'items[3]' => '2', 'items[9]' => '0', 'flag' => '1', 'nested[note]' => 'kept',
        ], $fields);
    }
}
