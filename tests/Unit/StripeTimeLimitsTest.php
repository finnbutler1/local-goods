<?php

namespace Tests\Unit;

use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeSdkGateway;
use App\Services\Payments\StripeSendKey;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

/** How long a page waits for Stripe (ADR 0057). The real gateway; nothing leaves this computer. */
class StripeTimeLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The library keeps one client for the whole process: start from its own limits.
        CurlClient::instance()->setTimeout(CurlClient::DEFAULT_TIMEOUT)->setConnectTimeout(CurlClient::DEFAULT_CONNECT_TIMEOUT);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    public function test_a_stripe_call_gives_up_after_20_seconds_and_5_to_connect_with_one_more_try(): void
    {
        $seen = null;
        ApiRequestor::setHttpClient(new class($seen) implements ClientInterface
        {
            public function __construct(private ?array &$seen) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->seen = [CurlClient::instance()->getTimeout(), CurlClient::instance()->getConnectTimeout(), $maxNetworkRetries];

                return ['{"object":"balance","available":[],"pending":[]}', 200, []];
            }
        });

        (new StripeSdkGateway('sk_test_fake'))->retrieveBalance();

        $this->assertSame([20, 5, 1], $seen);
    }

    /** A real wait that runs out, on a local address that takes the call and never answers. */
    public function test_a_wait_that_runs_out_is_unknown_never_refused(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'http://'.stream_socket_get_name($silent, false);
        ApiRequestor::setHttpClient(new class($url) implements ClientInterface
        {
            public function __construct(private string $url) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return CurlClient::instance()->setTimeout(1)->request($method, $this->url, $headers, $params, $hasFile, $apiMode, 0);
            }
        });

        try {
            (new StripeSdkGateway('sk_test_fake'))->createTransfer(['amount' => 100, 'currency' => 'usd', 'destination' => 'acct_example'], 'lg-transfer-example-r1-1-0');
            $this->fail('It never answered.');
        } catch (StripeGatewayException $e) {
            $this->assertFalse($e->definite);
        } finally {
            fclose($silent);
        }
    }

    /** Two tries, with the short pause between them, end long before another request may take the row over. */
    public function test_a_send_is_over_well_before_it_can_be_taken_over(): void
    {
        $this->assertLessThan(StripeSendKey::STILL_SENDING_MINUTES * 60 / 2, 2 * StripeSdkGateway::TIMEOUT_SECONDS + 5);
    }
}
