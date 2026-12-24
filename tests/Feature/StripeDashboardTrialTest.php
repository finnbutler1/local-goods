<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\StripeEvent;
use App\Support\StripeEnvironment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * What Stripe's test mode really sent in the ADR 0051 trial of 2026-12-23
 * (scripts/stripe-trial-dashboard-changes.php), as facts the code will rely
 * on, plus a check that the trial's events change nothing here and that the
 * committed payloads stayed scrubbed.
 */
class StripeDashboardTrialTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeStripe;

    private const DIR = __DIR__.'/../Fixtures/stripe/dashboard';

    /** @return list<array> the trial's events, oldest first */
    private static function events(?string $type = null): array
    {
        $events = array_map(fn ($f) => json_decode(file_get_contents($f), true, flags: JSON_THROW_ON_ERROR), glob(self::DIR.'/event-*.json'));

        return array_values(array_filter($events, fn ($e) => $type === null || $e['type'] === $type));
    }

    private static function object(string $name): array
    {
        return json_decode(file_get_contents(self::DIR.'/object-'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_pending_refund_has_already_taken_the_money(): void
    {
        $pending = array_values(array_filter(self::events('refund.created'), fn ($e) => $e['data']['object']['status'] === 'pending'));

        $this->assertCount(1, $pending);
        $this->assertNotEmpty($pending[0]['data']['object']['balance_transaction']);
    }

    public function test_a_failed_refund_has_one_movement_out_and_another_back(): void
    {
        $refund = self::object('refund-failed');

        $this->assertSame('failed', $refund['status']);
        $this->assertSame([-2000, 2000], [$refund['balance_transaction']['amount'], $refund['failure_balance_transaction']['amount']]);
        $this->assertNotSame($refund['balance_transaction']['id'], $refund['failure_balance_transaction']['id']);
    }

    public function test_a_dispute_carries_no_tag_and_its_fee_is_apart_from_the_amount(): void
    {
        $won = self::object('dispute-won');

        $this->assertSame(StripeEnvironment::UNTAGGED, StripeEnvironment::of($won['metadata']), 'Its payment says whose it is');
        $this->assertNotEmpty($won['payment_intent']);
        $this->assertSame([[-2000, 1500], [2000, 0]], array_map(fn ($t) => [$t['amount'], $t['fee']], $won['balance_transactions']));
        $this->assertCount(2, array_unique(array_column($won['balance_transactions'], 'id')));
        $this->assertCount(1, self::object('dispute-lost')['balance_transactions'], 'Losing takes nothing more');
        $this->assertSame([], self::object('dispute-warning_closed')['balance_transactions'], 'An inquiry moves nothing');
    }

    public function test_each_reversal_has_its_own_movement(): void
    {
        $last = self::events('transfer.reversed')[1]['data']['object'];

        $this->assertSame([750, 500], array_column($last['reversals']['data'], 'amount'));
        $this->assertCount(2, array_unique(array_column($last['reversals']['data'], 'balance_transaction')));
    }

    public function test_the_trials_events_change_nothing_here(): void
    {
        $this->fakeStripe();

        foreach (self::events() as $event) {
            $outcome = $this->postWebhook($event)->assertOk()->json('outcome');
            $this->assertStringStartsWith('ignored: ', $outcome);
            if (! str_starts_with($event['type'], 'charge.dispute.')) {
                $this->assertSame('ignored: other environment', $outcome, $event['type']);
            }
        }

        $this->assertSame(0, CreditLedgerEntry::count());
        $this->assertSame(count(array_filter(self::events(), fn ($e) => str_starts_with($e['type'], 'charge.dispute.'))), StripeEvent::count(), 'Only the untagged disputes are logged');
    }

    public function test_the_payloads_hold_no_real_ids_emails_keys_or_card_details(): void
    {
        foreach (glob(self::DIR.'/*.json') as $file) {
            $text = file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression('/(?<![A-Za-z0-9_])(?!fake_)[a-z]{2,6}_(?=[a-z]*[0-9A-Z])[A-Za-z0-9]{8,}/', $text, basename($file));
            $this->assertDoesNotMatchRegularExpression('/@|whsec_|[srp]k_(test|live)_/', $text, basename($file));
            foreach (['authorization_code', 'network_transaction_id', 'exp_month', 'exp_year', 'last4', 'fingerprint', 'client_secret', 'evidence'] as $field) {
                $this->assertDoesNotMatchRegularExpression('/"'.$field.'": ("(?!fake-removed)|\{)/', $text, basename($file).' '.$field);
            }
        }
    }
}
