<?php

namespace Tests\Unit;

use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeSdkGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * The real gateway, with Stripe's HTTP answers faked (ADR 0048): only a
 * clear refusal means Stripe made nothing. Everything else is unknown.
 */
class StripeUnclearAnswerTest extends TestCase
{
    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    public static function answers(): array
    {
        return [
            'key in use' => [409, 'invalid_request_error', 'idempotency_key_in_use', false],
            'key in use, as a 400' => [400, 'invalid_request_error', 'idempotency_key_in_use', false],
            'key used with other details' => [400, 'idempotency_error', null, false],
            'rate limited' => [429, 'invalid_request_error', 'rate_limit', false],
            'signed out' => [401, 'invalid_request_error', null, false],
            'request timeout' => [408, 'api_error', null, false],
            'Stripe error' => [500, 'api_error', null, false],
            'Stripe down' => [503, 'api_error', null, false],
            'balance too low' => [400, 'invalid_request_error', 'balance_insufficient', true],
            'card declined' => [402, 'card_error', 'card_declined', true],
            'not allowed' => [403, 'invalid_request_error', null, true],
            'no such object' => [404, 'invalid_request_error', 'resource_missing', true],
        ];
    }

    #[DataProvider('answers')]
    public function test_only_a_clear_refusal_counts_as_refused(int $status, string $type, ?string $code, bool $refused): void
    {
        $this->stripeAnswers(fn () => [json_encode(['error' => ['type' => $type, 'code' => $code, 'message' => 'An example message.']]), $status, []]);

        $e = $this->send();

        $this->assertSame($refused, $e->definite);
        if (! $refused) {
            $this->assertStringNotContainsString('refused', $e->getMessage());
        }
    }

    public function test_a_lost_connection_and_an_unreadable_reply_are_unknown(): void
    {
        $this->stripeAnswers(fn () => throw new ApiConnectionException('Timed out.'));
        $this->assertFalse($this->send()->definite);

        $this->stripeAnswers(fn () => ['<html>not json</html>', 200, []]);
        $this->assertFalse($this->send()->definite);
    }

    public function test_a_lookup_reads_every_page(): void
    {
        $asked = [];
        $this->stripeAnswers(function (string $url, array $params) use (&$asked) {
            $asked[] = $params;
            $from = isset($params['starting_after']) ? 100 : 0;
            $count = $from === 0 ? 100 : 30;
            $data = array_map(fn ($n) => ['id' => 'tr_test_'.$n, 'object' => 'transfer', 'amount' => 1], range($from + 1, $from + $count));

            return [json_encode(['object' => 'list', 'url' => '/v1/transfers', 'has_more' => $from === 0, 'data' => $data]), 200, []];
        });

        $this->assertCount(130, $this->gateway()->findTransfers('MPG-EXAMPLE'));
        $this->assertCount(2, $asked);
        $this->assertSame('MPG-EXAMPLE', $asked[0]['transfer_group']);
    }

    private function gateway(): StripeSdkGateway
    {
        return new StripeSdkGateway('sk_test_fake');
    }

    private function send(): StripeGatewayException
    {
        try {
            $this->gateway()->createTransfer(['amount' => 1, 'currency' => 'usd', 'destination' => 'acct_test_fake'], 'lg-transfer-fake-r1-1-0');
        } catch (StripeGatewayException $e) {
            return $e;
        }
        $this->fail('The call should have failed.');
    }

    private function stripeAnswers(callable $answer): void
    {
        ApiRequestor::setHttpClient(new class($answer) implements ClientInterface
        {
            public function __construct(private $answer) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return ($this->answer)($absUrl, $params);
            }
        });
    }
}
