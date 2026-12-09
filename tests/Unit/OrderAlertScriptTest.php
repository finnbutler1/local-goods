<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * resources/js/order-alert.js, the merchant dashboard's new-order alert, run
 * with node against a fake page, fetch and clock (tests/js/order-alert-harness.mjs).
 * The server side is MerchantNewOrdersTest; this checks what the open tab does
 * with the answers.
 */
class OrderAlertScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../resources/js/order-alert.js';

    private const HARNESS = __DIR__.'/../js/order-alert-harness.mjs';

    private const PAGE = ['orderAlertUrl' => '/merchant/orders/new', 'orderAlertAfter' => '475', 'orderAlertScope' => 'sb-0123456789abcdef', 'orderAlertSince' => '1796700000'];

    /** @return array{asked: list<string>, report: list<array<string, mixed>>, stillPolling: bool, session: array<string, string>} */
    private function play(array $steps, array $page = [], array $session = []): array
    {
        exec('command -v node', $found, $missing);
        if ($missing !== 0) {
            $this->markTestSkipped('node is not installed.');
        }

        $scenario = ['dataset' => array_merge(self::PAGE, $page), 'steps' => $steps, 'session' => (object) $session];
        exec('node '.escapeshellarg(self::HARNESS).' '.escapeshellarg(self::SCRIPT).' '.escapeshellarg(json_encode($scenario)).' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));

        return json_decode(implode("\n", $out), true);
    }

    /** @return list<?string> the banner after each step (null = hidden) */
    private function banners(array $result): array
    {
        return array_values(array_map(fn ($r) => $r['banner'], array_filter($result['report'], fn ($r) => array_key_exists('banner', $r))));
    }

    /** @return array<string, string> the query of the n-th poll */
    private function query(array $result, int $n): array
    {
        parse_str((string) parse_url($result['asked'][$n], PHP_URL_QUERY), $query);

        return $query;
    }

    private static function answer(int $latest, array $orders = [], string $scope = 'sb-0123456789abcdef', int $now = 1796700010): array
    {
        return ['respond' => ['status' => 200, 'body' => ['latest' => $latest, 'scope' => $scope, 'now' => $now, 'orders' => $orders, 'more' => 0]]];
    }

    private static function order(int $id, string $message = 'New to-go order from J.R.: 2× Dan dan noodles · $12.40'): array
    {
        return ['id' => $id, 'kind' => 'to_go_order', 'state' => 'received', 'initials' => 'J.R.', 'amount' => '$12.40', 'summary' => null,
            'message' => $message, 'url' => "/merchant?order={$id}#order-{$id}"];
    }

    public function test_a_newer_sale_shows_its_message_in_the_banner_and_the_polite_line(): void
    {
        $result = $this->play([self::answer(475), self::answer(476, [self::order(476)])]);

        $this->assertSame([null, 'New to-go order from J.R.: 2× Dan dan noodles · $12.40'], $this->banners($result));
        $this->assertSame('New to-go order from J.R.: 2× Dan dan noodles · $12.40', end($result['report'])['live']);
        $this->assertSame(['after' => '475', 'scope' => 'sb-0123456789abcdef', 'since' => '1796700000'], $this->query($result, 0));
        $this->assertSame('476', $this->query($result, 2)['after'], 'The cursor moves to the highest id seen');
        $this->assertSame('1796700010', $this->query($result, 2)['since']);
    }

    public function test_several_sales_say_how_many_and_the_latest(): void
    {
        $held = self::order(478, 'Waiting for review: payment of $20.00 from J.R.');
        $result = $this->play([self::answer(478, [self::order(477), $held])]);

        $this->assertSame(['2 new sales · latest: Waiting for review: payment of $20.00 from J.R.'], $this->banners($result));
    }

    /** Finn's run (2026-12-08): the shared sandbox session was the employee for a while. */
    public function test_a_refused_poll_slows_down_but_does_not_end_the_alerts(): void
    {
        $result = $this->play([
            self::answer(475),
            ['respond' => ['status' => 403, 'body' => []]],
            ['respond' => ['status' => 404, 'body' => []]],
            self::answer(476, [self::order(476)]),
        ]);

        $this->assertCount(5, $result['asked'], 'The tab keeps asking after refused polls');
        $this->assertSame('New to-go order from J.R.: 2× Dan dan noodles · $12.40', $this->banners($result)[3]);
        $this->assertTrue($result['stillPolling']);
    }

    public function test_signed_out_ends_the_alerts(): void
    {
        $result = $this->play([self::answer(475), ['respond' => ['status' => 401, 'body' => []]], self::answer(476, [self::order(476)])]);

        $this->assertCount(2, $result['asked']);
        $this->assertFalse($result['stillPolling']);
    }

    /** A new database (a sandbox started elsewhere, Start over): the cursor takes its latest, even if lower. */
    public function test_an_answer_from_another_database_resets_the_cursor_to_its_latest(): void
    {
        $result = $this->play([
            self::answer(461, [self::order(461)], 'sb-fedcba9876543210'),
            self::answer(461, [], 'sb-fedcba9876543210'),
        ]);

        $this->assertSame('New to-go order from J.R.: 2× Dan dan noodles · $12.40', $this->banners($result)[0]);
        $this->assertSame(['after' => '461', 'scope' => 'sb-fedcba9876543210', 'since' => '1796700010'], $this->query($result, 1));
    }

    /** The page shown right after this tab took a pay-code payment remembers it for this tab only. */
    public function test_the_tab_that_took_a_payment_moves_its_own_cursor_past_it(): void
    {
        $result = $this->play([self::answer(480)], ['orderAlertAfter' => '470', 'orderAlertOwn' => '480']);

        $this->assertSame('480', $this->query($result, 0)['after']);
        $this->assertSame(['scope' => 'sb-0123456789abcdef', 'id' => 480], json_decode($result['session']['lg-order-alert-own'], true));
    }

    public function test_a_page_back_from_the_cache_picks_up_its_own_payment(): void
    {
        // Another page in this tab took payment 480; this older page comes back with cursor 475.
        $result = $this->play([['pageshow' => true], self::answer(480)], [], ['lg-order-alert-own' => json_encode(['scope' => 'sb-0123456789abcdef', 'id' => 480])]);

        $this->assertSame('480', $this->query($result, 0)['after']);
        $this->assertSame([null, null], $this->banners($result));
    }

    public function test_an_own_sale_from_another_database_is_ignored(): void
    {
        $result = $this->play([self::answer(475)], [], ['lg-order-alert-own' => json_encode(['scope' => 'live', 'id' => 9000])]);

        $this->assertSame('475', $this->query($result, 0)['after']);
    }

    public function test_a_poll_that_answers_while_a_form_is_being_sent_shows_nothing(): void
    {
        $result = $this->play([self::answer(475), ['submit' => true], self::answer(476, [self::order(476)])]);

        $this->assertSame([null, null, null], $this->banners($result));
    }

    public function test_a_cancelled_submit_does_not_silence_the_alert(): void
    {
        $result = $this->play([self::answer(475), ['submit' => true, 'prevented' => true], self::answer(476, [self::order(476)])]);

        $this->assertSame('New to-go order from J.R.: 2× Dan dan noodles · $12.40', $this->banners($result)[2]);
    }
}
