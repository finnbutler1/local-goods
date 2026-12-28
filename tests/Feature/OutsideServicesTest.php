<?php

namespace Tests\Feature;

use App\Services\Ai\ClaudeClient;
use App\Services\Geo\DcMarGeocoder;
use App\Services\Geo\GeocodeResult;
use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeSdkGateway;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\OutsideServices;
use Tests\TestCase;
use Throwable;

/** The guard that stops any test from contacting a real outside service (ADR 0057), tried with the real client of each one the app uses. */
class OutsideServicesTest extends TestCase
{
    public function test_dc_addresses_stripe_anthropic_and_amazon_are_each_stopped_and_written_down(): void
    {
        $this->assertSame(GeocodeResult::UNAVAILABLE, app(DcMarGeocoder::class)->geocode('1700 K St NW')->status, 'The app handles it, so only the guard notices');
        $this->assertSame([parse_url(config('districts.mar_address_points_url'), PHP_URL_HOST)], OutsideServices::taken());

        $this->stopped('api.stripe.com', StripeGatewayException::class, fn () => (new StripeSdkGateway('sk_test_fake'))->retrieveBalance());

        config(['services.anthropic.key' => 'not-a-real-key']);
        $this->stopped('api.anthropic.com', Throwable::class, fn () => (new ClaudeClient)->json('Example', 'Example', ['type' => 'object']));

        config(['mail.default' => 'ses', 'services.ses' => ['key' => 'not-a-real-key', 'secret' => 'not-a-real-secret', 'region' => 'us-east-1']]);
        $this->stopped('email.us-east-1.amazonaws.com', Throwable::class, fn () => Mail::raw('Example', fn ($m) => $m->to('someone@inbox.test')->subject('Example')));
    }

    public function test_a_test_that_tries_one_fails(): void
    {
        app(DcMarGeocoder::class)->geocode('1700 K St NW');

        try {
            $this->failIfAnOutsideServiceWasCalled();
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('A test tried to contact a real outside service: '.parse_url(config('districts.mar_address_points_url'), PHP_URL_HOST), $e->getMessage());

            return;
        }
        $this->fail('It must fail.');
    }

    /** The guard sees what goes through the usual libraries: the app opens no connection any other way. */
    public function test_the_app_opens_no_connection_the_guard_would_miss(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/\b(fsockopen|pfsockopen|stream_socket_client|socket_connect|curl_init|SoapClient|ftp_connect)\b|(file_get_contents|fopen|copy)\(\s*[\'"]https?:|CURLOPT_PROXY|withoutProxy|[\'"]proxy[\'"]\s*=>/', file_get_contents($file->getPathname()))) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertSame([], $found);
    }

    private function stopped(string $host, string $error, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            $this->assertInstanceOf($error, $e);
            $this->assertSame([$host], OutsideServices::taken());

            return;
        }
        $this->fail("{$host} answered.");
    }
}
