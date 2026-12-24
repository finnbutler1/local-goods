<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\MerchantPayout;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Models\User;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The ADR 0051 records: the database itself refuses a second copy of a
 * change, a movement, a settlement or a ledger line for one, and the models
 * refuse edits, deletes and rows that don't make sense.
 */
class StripeChangesModelTest extends TestCase
{
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::factory()->role(Role::PlatformAdmin)->create();
    }

    public function test_a_stripe_change_is_saved_once(): void
    {
        $this->stripeChange(['stripe_id' => 're_fake_Same']);
        $this->assertRefusedByTheDatabase(fn () => $this->stripeChange(['stripe_id' => 're_fake_Same']));
        $this->assertSame(1, StripeChange::count());
    }

    public function test_a_movement_is_saved_once_whatever_change_it_is_sent_with(): void
    {
        $this->stripeMovement($this->stripeChange(), ['balance_transaction_id' => 'txn_fake_Same']);
        $this->assertRefusedByTheDatabase(fn () => $this->stripeMovement($this->stripeChange(), ['balance_transaction_id' => 'txn_fake_Same']));
        $this->assertSame(1, StripeMovement::count());
    }

    public function test_ids_that_differ_only_by_capitals_are_different(): void
    {
        $change = $this->stripeChange(['stripe_id' => 're_fake_aB']);
        $this->stripeChange(['stripe_id' => 're_fake_Ab']);
        $this->stripeMovement($change, ['balance_transaction_id' => 'txn_fake_aB']);
        $this->stripeMovement($change, ['balance_transaction_id' => 'txn_fake_Ab']);

        $this->assertSame($change->id, StripeChange::where('stripe_id', 're_fake_aB')->sole()->id);
        $this->assertSame(2, $change->movements()->count());
    }

    public function test_a_movement_or_settlement_has_one_ledger_line_of_each_type(): void
    {
        $change = $this->stripeChange();
        foreach ([$this->stripeMovement($change), $this->shortfallSettlement($change, $this->admin)] as $source) {
            $this->ledgerLineFor($source);
            $this->ledgerLineFor($source, CreditLedgerEntry::TYPE_EMPLOYER_REFUND_RELEASED);
            $this->assertRefusedByTheDatabase(fn () => $this->ledgerLineFor($source));
            $this->assertSame(2, $source->ledgerEntries()->count());
        }

        // Two movements of one change each have their own line; ordinary lines have no movement and never clash.
        $this->ledgerLineFor($this->stripeMovement($change));
        $this->assertGreaterThan(1, CreditLedgerEntry::whereNull('stripe_movement_id')->where('type', CreditLedgerEntry::TYPE_PURCHASE)->count());
    }

    public function test_a_refused_repeat_leaves_nothing_behind(): void
    {
        $this->ledgerLineFor($this->stripeMovement($this->stripeChange(), ['balance_transaction_id' => 'txn_fake_Same']));
        $before = $this->moneyRows();

        $this->assertRefusedByTheDatabase(function () {
            $change = $this->stripeChange();
            $this->ledgerLineFor($this->stripeMovement($change));
            $this->stripeMovement($change, ['balance_transaction_id' => 'txn_fake_Same']);
        });

        $this->assertEquals($before, $this->moneyRows());
    }

    public function test_a_double_click_settles_once(): void
    {
        $change = $this->stripeChange();
        $settlement = $this->shortfallSettlement($change, $this->admin);
        $this->assertRefusedByTheDatabase(fn () => $this->shortfallSettlement($change, $this->admin, ['request_key' => $settlement->request_key]));
        $this->shortfallSettlement($change, $this->admin, ['method' => StripeShortfallSettlement::COVER, 'amount_cents' => 3000, 'reviewed_against_cents' => 3000]);
        $this->assertSame(2, $change->settlements()->count(), 'A shortfall can be settled in parts');
    }

    public function test_records_are_never_edited_or_deleted(): void
    {
        $change = $this->stripeChange();
        $movement = $this->stripeMovement($change);
        $settlement = $this->shortfallSettlement($change, $this->admin);

        $this->assertRefused(fn () => $movement->update(['amount_cents' => -1]));
        $this->assertRefused(fn () => $settlement->update(['reason' => 'Another reason']));
        $this->assertRefused(fn () => $change->fresh()->update(['stripe_id' => 're_fake_other']));
        $this->assertRefused(fn () => $change->fresh()->update(['credit_purchase_id' => null]));
        foreach ([$movement, $settlement, $change] as $record) {
            $this->assertRefused(fn () => $record->delete());
        }

        $change->fresh()->update(['status' => 'failed', 'read_at_ms' => 1]);
        $this->assertSame('failed', $change->fresh()->status);
    }

    public function test_a_waiting_change_gets_its_purchase_later(): void
    {
        $purchase = $this->stripeChange()->credit_purchase_id;
        $waiting = $this->stripeChange(['credit_purchase_id' => null, 'state' => StripeChange::STATE_WAITING]);

        $this->assertRefused(fn () => $waiting->fresh()->update(['state' => StripeChange::STATE_RECORDED]), 'must say which record');
        $waiting->update(['credit_purchase_id' => $purchase, 'state' => StripeChange::STATE_RECORDED]);
        $this->assertSame($purchase, $waiting->fresh()->creditPurchase->id);
    }

    public function test_rows_that_make_no_sense_are_refused(): void
    {
        $change = $this->stripeChange();
        $bidAdmin = User::factory()->role(Role::BidAdmin)->create();

        $this->assertRefused(fn () => $this->stripeChange(['kind' => 'payout']), 'known kind');
        $this->assertRefused(fn () => $this->stripeChange(['merchant_payout_id' => MerchantPayout::orderBy('id')->first()->id]), 'never two');
        $this->assertRefused(fn () => $this->stripeMovement($change, ['type' => 'other']), 'Unknown');
        $this->assertRefused(fn () => $this->stripeMovement($change, ['balance_transaction_id' => ' ']), 'own id');
        $this->assertRefused(fn () => $this->stripeMovement($change, ['amount_cents' => 10000]), 'wrong sign');
        $this->assertRefused(fn () => $this->stripeMovement($change, ['type' => StripeMovement::TYPE_REFUND_FAILED]), 'wrong sign');
        $this->assertRefused(fn () => $this->stripeMovement($change, ['recorded_via' => StripeMovement::VIA_ADMIN]), 'by whom');
        $this->assertRefused(fn () => $this->shortfallSettlement($change, $this->admin, ['reason' => ' ']), 'a reason');
        $this->assertRefused(fn () => $this->shortfallSettlement($change, $this->admin, ['method' => 'ignore']), 'collect or cover');
        $this->assertRefused(fn () => $this->shortfallSettlement($change, $this->admin, ['amount_cents' => 7001]), 'never more');
        $this->assertRefused(fn () => $this->shortfallSettlement($change, $bidAdmin), 'platform admin');
        $this->assertSame([1, 0, 0], [StripeChange::count(), StripeMovement::count(), StripeShortfallSettlement::count()]);
    }

    private function assertRefusedByTheDatabase(Closure $write): void
    {
        try {
            DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a duplicate.');
    }

    private function assertRefused(Closure $write, string $because = ''): void
    {
        try {
            $write();
        } catch (LogicException $e) {
            $this->assertStringContainsString($because, $e->getMessage());

            return;
        }
        $this->fail('The model accepted it.');
    }
}
