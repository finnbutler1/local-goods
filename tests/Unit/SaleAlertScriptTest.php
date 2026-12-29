<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * resources/js/sale-alert.js, the merchant sale pop-up on every merchant page,
 * run with node against a fake page, fetch and clock
 * (tests/js/sale-alert-harness.mjs). It shows each batch through the page's
 * toast area (window.LocalGoods.toast, resources/js/toast.js). The server side
 * is MerchantNewOrdersTest; in a real browser, tests/e2e/merchant-sale-toast.spec.mjs.
 */
class SaleAlertScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../resources/js/sale-alert.js';

    private const HARNESS = __DIR__.'/../js/sale-alert-harness.mjs';

    private const SCOPE = 'sb-0123456789abcdef';

    private const PAGE = ['saleAlertUrl' => '/merchant/orders/new', 'saleAlertMerchant' => 'Farragut Grind', 'saleAlertAfter' => '475', 'saleAlertScope' => self::SCOPE, 'saleAlertSince' => '1796700000'];

    private const NEW_SALE = 'J.R. just bought 2× Dan dan noodles · $12.40 (to go)';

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

    /** @return list<?string> the toast each step showed (null = none) */
    private function toasts(array $result): array
    {
        return array_values(array_map(fn ($r) => $r['toast'], array_filter($result['report'], fn ($r) => array_key_exists('toast', $r))));
    }

    /** @return array<string, string> the query of the n-th poll */
    private function query(array $result, int $n): array
    {
        parse_str((string) parse_url($result['asked'][$n], PHP_URL_QUERY), $query);

        return $query;
    }

    private static function answer(int $latest, array $orders = [], string $scope = self::SCOPE, int $now = 1796700010, string $merchant = 'Farragut Grind'): array
    {
        return ['respond' => ['status' => 200, 'body' => ['merchant' => $merchant, 'latest' => $latest, 'scope' => $scope, 'now' => $now, 'orders' => $orders, 'more' => 0]]];
    }

    private static function order(int $id, string $message = self::NEW_SALE): array
    {
        return ['id' => $id, 'kind' => 'to_go_order', 'state' => 'received', 'initials' => 'J.R.', 'amount' => '$12.40', 'summary' => null,
            'message' => $message, 'url' => "/merchant?order={$id}#order-{$id}"];
    }

    private static function cursor(int $after, int $since = 1796699990, string $scope = self::SCOPE): array
    {
        return ['lg-sale-alert-cursor' => json_encode(['scope' => $scope, 'after' => $after, 'since' => $since])];
    }

    public function test_a_newer_sale_shows_its_message_as_a_toast(): void
    {
        $result = $this->play([self::answer(475), self::answer(476, [self::order(476)])]);

        $this->assertSame([null, self::NEW_SALE], $this->toasts($result));
        $this->assertSame(['after' => '475', 'scope' => self::SCOPE, 'since' => '1796700000'], $this->query($result, 0));
        $this->assertSame('476', $this->query($result, 2)['after'], 'The cursor moves to the highest id seen');
        $this->assertSame('1796700010', $this->query($result, 2)['since']);
    }

    public function test_several_sales_make_one_toast_saying_how_many_and_the_latest(): void
    {
        $held = self::order(478, 'Waiting for a person: $20.00 from J.R. (in person)');
        $result = $this->play([self::answer(478, [self::order(477), $held])]);

        $this->assertSame(['2 new sales · latest: Waiting for a person: $20.00 from J.R. (in person)'], $this->toasts($result));
        $this->assertSame(1, $result['report'][1]['shown']);
    }

    /** Inside a sandbox, Change merchant in another tab: the toast says where. */
    public function test_a_sale_for_another_viewed_merchant_names_it(): void
    {
        $result = $this->play([self::answer(476, [self::order(476)], merchant: 'Connecticut Noodle Bar')]);

        $this->assertSame([self::NEW_SALE.' at Connecticut Noodle Bar'], $this->toasts($result));
    }

    public function test_a_refused_poll_slows_down_but_does_not_end_the_alerts(): void
    {
        $result = $this->play([
            self::answer(475),
            ['respond' => ['status' => 403, 'body' => []]],
            ['respond' => ['status' => 404, 'body' => []]],
            self::answer(476, [self::order(476)]),
        ]);

        $this->assertCount(5, $result['asked'], 'The tab keeps asking after refused polls');
        $this->assertSame(self::NEW_SALE, $this->toasts($result)[3]);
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

        $this->assertSame(self::NEW_SALE, $this->toasts($result)[0]);
        $this->assertSame(['after' => '461', 'scope' => 'sb-fedcba9876543210', 'since' => '1796700010'], $this->query($result, 1));
    }

    /** Moving from one merchant page to the next in a tab never loses a sale that came in meanwhile. */
    public function test_the_next_page_in_a_tab_carries_on_from_the_last_answer(): void
    {
        // The new page was drawn when the list already had 480; this tab had only seen up to 475.
        $result = $this->play([self::answer(480, [self::order(480)])], ['saleAlertAfter' => '480'], self::cursor(475));

        $this->assertSame(['after' => '475', 'scope' => self::SCOPE, 'since' => '1796699990'], $this->query($result, 0));
        $this->assertSame([self::NEW_SALE], $this->toasts($result));
        $this->assertSame(['scope' => self::SCOPE, 'after' => 480, 'since' => 1796700010], json_decode($result['session']['lg-sale-alert-cursor'], true));
    }

    public function test_a_saved_cursor_from_another_database_or_over_an_hour_old_is_not_used(): void
    {
        $this->assertSame('475', $this->query($this->play([self::answer(475)], [], self::cursor(400, scope: 'live')), 0)['after']);
        $this->assertSame('475', $this->query($this->play([self::answer(475)], [], self::cursor(400, since: 1796690000)), 0)['after']);
    }

    /** The page shown right after this tab took a pay-code payment: never a toast for that one sale. */
    public function test_the_tab_that_took_a_payment_skips_that_sale_only(): void
    {
        $result = $this->play(
            [self::answer(481, [self::order(479), self::order(480), self::order(481)])],
            ['saleAlertAfter' => '480', 'saleAlertOwn' => '480'],
            self::cursor(478),
        );

        $this->assertSame('478', $this->query($result, 0)['after']);
        $this->assertSame(['2 new sales · latest: '.self::NEW_SALE], $this->toasts($result), 'Sales 479 and 481, never its own 480');
        $this->assertSame(['scope' => self::SCOPE, 'ids' => [480]], json_decode($result['session']['lg-sale-alert-own'], true));
    }

    public function test_its_own_sale_stays_skipped_on_later_pages_of_the_tab(): void
    {
        $own = ['lg-sale-alert-own' => json_encode(['scope' => self::SCOPE, 'ids' => [480]])];
        $result = $this->play([self::answer(480, [self::order(480)])], [], $own + self::cursor(479));

        $this->assertSame([null], $this->toasts($result));
    }

    public function test_an_own_sale_from_another_database_is_ignored(): void
    {
        $own = ['lg-sale-alert-own' => json_encode(['scope' => 'live', 'ids' => [476]])];
        $result = $this->play([self::answer(476, [self::order(476)])], [], $own);

        $this->assertSame([self::NEW_SALE], $this->toasts($result));
    }

    public function test_a_poll_that_answers_while_a_form_is_being_sent_changes_nothing(): void
    {
        $result = $this->play([self::answer(475), ['submit' => true], self::answer(476, [self::order(476)])]);

        $this->assertSame([null, null, null], $this->toasts($result));
        $this->assertSame(475, json_decode($result['session']['lg-sale-alert-cursor'], true)['after'], 'The next page in this tab shows it');
    }

    /**
     * Live, 2026-12-10: an answer said latest 1963 with no orders, the tab moved to 1963 and
     * that sale never popped up. Within one database the cursor only moves over listed sales.
     */
    public function test_a_latest_with_no_orders_never_moves_the_cursor_past_an_unshown_sale(): void
    {
        $result = $this->play([
            self::answer(476),
            self::answer(476, [self::order(476)]),
        ]);

        $this->assertSame('475', $this->query($result, 1)['after'], 'Still asking for everything after 475');
        $this->assertSame([null, self::NEW_SALE], $this->toasts($result));
        $this->assertSame('476', $this->query($result, 2)['after']);
    }

    /** More than the answer lists: they were counted in the toast, so the cursor moves to latest. */
    public function test_sales_counted_in_more_move_the_cursor_to_latest(): void
    {
        $answer = self::answer(482, [self::order(476), self::order(477)]);
        $answer['respond']['body']['more'] = 5;
        $result = $this->play([$answer]);

        $this->assertSame(['7 new sales · latest: '.self::NEW_SALE], $this->toasts($result));
        $this->assertSame('482', $this->query($result, 1)['after']);
    }

    /** Its own pay-code sale is not shown again, but the cursor still moves past it. */
    public function test_an_own_sale_moves_the_cursor_without_a_toast(): void
    {
        $result = $this->play([self::answer(476, [self::order(476)])], ['saleAlertOwn' => '476']);

        $this->assertSame([null], $this->toasts($result));
        $this->assertSame('476', $this->query($result, 1)['after']);
    }

    public function test_a_cancelled_submit_does_not_silence_the_alert(): void
    {
        $result = $this->play([self::answer(475), ['submit' => true, 'prevented' => true], self::answer(476, [self::order(476)])]);

        $this->assertSame(self::NEW_SALE, $this->toasts($result)[2]);
    }
}
