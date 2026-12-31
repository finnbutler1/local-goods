<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\EmployerTermsAcceptance;
use App\Models\Feedback;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\MerchantProduct;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Districts\MerchantApplications;
use App\Services\Invitations\Invitations;
use App\Services\PayCodes;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * Changing an id in a URL or a form never reaches someone else's record
 * (ADR 0050, item 1). TenantIsolationTest and TenantWriteIsolationTest
 * cover two organizations in two districts; this covers people and
 * organizations side by side in the SAME district and employer, where only
 * the per-record check stands between them:
 *
 * - two employees at one employer: pay codes, receipts and corrections;
 * - two merchants in one district: menu items, pay codes, held payments,
 *   payouts and corrections;
 * - two employers in one district: purchases, Checkout returns, roster,
 *   people, invitations and allocations;
 * - feedback, invitation links and application status links (id + token).
 *
 * Every attempt must be refused (403/404, or a refusal on the page) and must
 * change nothing anywhere in the database.
 */
class PersonalRecordIdorTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private const IGNORED_TABLES = ['sessions', 'cache', 'cache_locks', 'migrations'];

    private const IGNORED_USER_COLUMNS = ['last_seen_at', 'previous_visit_at', 'first_login_at', 'updated_at'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_an_employee_cannot_reach_a_coworkers_pay_codes_receipts_or_corrections(): void
    {
        $me = $this->signIn(Role::Employee);
        $mine = $me->employee;
        $coworker = Employee::where('employer_id', $mine->employer_id)->whereKeyNot($mine->id)->orderBy('id')->firstOrFail();
        $theirCode = app(PayCodes::class)->issue($coworker, $this->demoMerchant(), 500);
        $theirReceipt = Redemption::where('employee_id', $coworker->id)->where('status', Redemption::STATUS_APPROVED)->orderBy('id')->firstOrFail();

        $this->assertNothingChanges(function () use ($me, $theirCode, $theirReceipt) {
            $this->actingAs($me)->post("/employee/pay-code/{$theirCode->id}/cancel", $this->confirmed())->assertNotFound();
            $this->actingAs($me)->getJson("/employee/pay-code/{$theirCode->id}/status")->assertNotFound();
            $this->actingAs($me)->post("/employee/redemptions/{$theirReceipt->id}/correction", ['reason' => 'wrong_amount', ...$this->confirmed()])->assertNotFound();
        });

        // Their wallet's figures and receipts aren't on mine.
        $page = $this->actingAs($me)->get('/employee')->assertOk()->getContent();
        $this->assertStringNotContainsString("pay-code/{$theirCode->id}", $page);
        $this->assertStringNotContainsString("redemptions/{$theirReceipt->id}/correction", $page);
    }

    public function test_a_merchant_cannot_reach_another_merchants_menu_codes_payments_or_payouts(): void
    {
        $me = $this->signIn(Role::Merchant);
        $mine = $me->merchant;
        $other = Merchant::whereKeyNot($mine->id)->where('district_id', $mine->district_id)
            ->whereHas('products')->orderBy('id')->firstOrFail();
        $theirProduct = MerchantProduct::where('merchant_id', $other->id)->orderBy('id')->firstOrFail();
        $theirCode = app(PayCodes::class)->issue(Employee::orderBy('id')->firstOrFail(), $other, 500);
        $theirSale = Redemption::where('merchant_id', $other->id)->orderBy('id')->firstOrFail();
        // A held in-person payment at their shop too: the one kind a merchant may cancel.
        $theirHeld = Redemption::where('merchant_id', $other->id)->where('status', Redemption::STATUS_UNDER_REVIEW)->orderBy('id')->first() ?? $theirSale;
        $theirPayout = MerchantPayout::where('merchant_id', $other->id)->orderBy('id')->firstOrFail();

        $this->assertNothingChanges(function () use ($me, $theirProduct, $theirCode, $theirSale, $theirHeld, $theirPayout) {
            $this->actingAs($me)->post("/merchant/menu/{$theirProduct->id}", ['name' => 'Changed', 'price' => '0.01', ...$this->confirmed()])->assertForbidden();
            // A code for another shop can't be confirmed or declined, typed in or by id.
            $this->actingAs($me)->post('/merchant/pay-code', ['pay_code' => $theirCode->code])->assertSessionHasErrors('pay_code');
            // By id, it was never looked up here: "Code not valid", back to the page.
            $this->actingAs($me)->post("/merchant/pay-code/{$theirCode->id}/confirm", ['fee_change' => 0])->assertSessionHasErrors('pay_code');
            $this->actingAs($me)->post("/merchant/pay-code/{$theirCode->id}/decline")->assertSessionHasErrors('pay_code');
            $this->actingAs($me)->post("/merchant/redemptions/{$theirHeld->id}/cancel", $this->confirmed(Confirmations::CANCEL_HELD_PAYMENT))->assertNotFound();
            $this->actingAs($me)->post("/merchant/redemptions/{$theirSale->id}/correction", ['reason' => 'wrong_amount', ...$this->confirmed()])->assertNotFound();
            $this->actingAs($me)->post("/merchant/payouts/{$theirPayout->id}/correction", ['reason' => 'missing', ...$this->confirmed()])->assertNotFound();
        });
    }

    public function test_an_hr_admin_cannot_reach_another_employer_in_the_same_district(): void
    {
        $me = $this->signIn(Role::EmployerAdmin);
        $mine = Employer::orderBy('id')->firstOrFail();
        [$other, $theirAdmin, $theirEmployee] = $this->secondEmployerInTheSameDistrict($mine);
        $theirPurchase = app(CreditLedger::class)->requestPurchase($other, 10000, 'IDOR-TEST-1');
        $theirInvite = app(Invitations::class)->create($theirAdmin, $other, Role::EmployerAdmin, 'their.invitee@inbox.test')['invitation'];
        $theirMembership = OrganizationMembership::where('user_id', $theirAdmin->id)->firstOrFail();
        $before = CreditLedgerEntry::where('employee_id', $theirEmployee->id)->count();

        $this->assertNothingChanges(function () use ($me, $theirPurchase, $theirInvite, $theirMembership, $theirEmployee) {
            foreach (['cancel', 'pay', 'checkout'] as $action) {
                $status = $this->actingAs($me)->post("/employer/purchases/{$theirPurchase->id}/{$action}", $this->confirmed(Confirmations::CANCEL_PURCHASE))->getStatusCode();
                $this->assertContains($status, [403, 404], "purchase {$action} answered {$status}");
            }
            $this->assertContains($this->actingAs($me)->getJson("/employer/purchases/{$theirPurchase->id}/status")->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->get("/employer/purchases/{$theirPurchase->id}/sandbox-return")->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->post("/employer/roster/{$theirEmployee->id}", ['display_name' => 'Changed', ...$this->confirmed()])->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->post("/employer/roster/{$theirEmployee->id}/remove", $this->confirmed())->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->get("/employer/people/{$theirMembership->id}/remove")->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->post("/employer/people/{$theirMembership->id}/remove", ['reason' => 'Synthetic check.', ...$this->confirmed(Confirmations::REMOVE_MEMBERSHIP)])->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->post("/employer/invitations/{$theirInvite->id}/revoke", $this->confirmed())->getStatusCode(), [403, 404]);
            $this->assertContains($this->actingAs($me)->post("/employer/invitations/{$theirInvite->id}/new-link", $this->confirmed())->getStatusCode(), [403, 404]);
        });

        // An allocation naming their employee gives them nothing (the form only looks inside my employer).
        $this->actingAs($me)->post('/employer/allocations', ['mode' => 'individual', 'tax_cover' => 'employee', 'employee_id' => $theirEmployee->id, 'amount' => '5', 'occasion' => 'welcome', ...$this->confirmed()]);
        $this->actingAs($me)->post('/employer/allocations', ['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'selected', 'employee_ids' => [$theirEmployee->id], 'amount' => '5', 'occasion' => 'welcome', ...$this->confirmed()]);
        $this->assertSame($before, CreditLedgerEntry::where('employee_id', $theirEmployee->id)->count());

        // Control: the same form does give to my own enrolled employee, so it was the employer check that stopped it.
        $myEmployee = $mine->employees()->receivingCredits()->orderBy('id')->firstOrFail();
        $mineBefore = CreditLedgerEntry::where('employee_id', $myEmployee->id)->count();
        $this->actingAs($me)->post('/employer/allocations', ['mode' => 'individual', 'tax_cover' => 'employee', 'employee_id' => $myEmployee->id, 'amount' => '5', 'occasion' => 'welcome'])->assertSessionHasNoErrors();
        $this->assertGreaterThan($mineBefore, CreditLedgerEntry::where('employee_id', $myEmployee->id)->count());
        $this->assertSame(CreditPurchase::STATUS_PENDING, $theirPurchase->fresh()->status);
        $this->assertNull($theirEmployee->fresh()->removed_at ?? null);
    }

    public function test_feedback_belongs_to_the_person_who_wrote_it(): void
    {
        $author = $this->signIn(Role::EmployerAdmin);
        $feedback = $author->feedback()->create(['page_url' => url('/employer'), 'category' => 'functionality', 'rating' => 3,
            'severity' => 'should_fix', 'comment' => 'Synthetic.']);
        $someoneElse = $this->signIn(Role::Employee);

        $this->assertNothingChanges(function () use ($someoneElse, $feedback) {
            $this->actingAs($someoneElse)->patch("/feedback/{$feedback->id}", ['comment' => 'Changed', 'rating' => 1])->assertForbidden();
        });
        $this->assertSame('Synthetic.', Feedback::find($feedback->id)->comment);
    }

    public function test_an_invitation_link_opens_only_its_own_invitation(): void
    {
        $admin = $this->signIn(Role::EmployerAdmin);
        $employer = Employer::orderBy('id')->firstOrFail();
        $mine = app(Invitations::class)->create($admin, $employer, Role::EmployerAdmin, 'mine@inbox.test');
        $theirs = app(Invitations::class)->create($admin, $employer, Role::EmployerAdmin, 'theirs@inbox.test')['invitation'];
        [, $myToken] = explode('.', $mine['link'] === null ? '' : substr($mine['link'], strrpos($mine['link'], '#') + 1), 2) + [null, null];
        $this->assertNotNull($myToken);
        $this->app['auth']->forgetGuards();

        // My token with their id: not valid, and nothing in the session points at theirs.
        $this->post('/invite', ['link' => "/invite#{$theirs->id}.{$myToken}"]);
        $this->assertNull(app(Invitations::class)->forLink("{$theirs->id}.{$myToken}"));
        $this->get('/invite/accept')->assertDontSee('theirs@inbox.test');
        $this->assertSame(Invitation::find($theirs->id)->token_hash, $theirs->token_hash);
    }

    public function test_an_application_status_link_opens_only_its_own_application(): void
    {
        $district = Merchant::orderBy('id')->firstOrFail()->district;
        $data = ['address' => '1700 K St NW', 'category' => 'cafe', 'independence_answer' => 'One shop, locally owned.'];
        [$mine, $myToken] = app(MerchantApplications::class)->submit(['business_name' => 'My Shop', 'contact_email' => 'me@inbox.test', ...$data], $district);
        [$theirs] = app(MerchantApplications::class)->submit(['business_name' => 'Their Shop', 'contact_email' => 'them@inbox.test', ...$data], $district);

        $this->assertNull(MerchantApplications::forKey("{$theirs->id}.{$myToken}"));
        $this->post('/apply/status', ['link' => "/apply/status#{$theirs->id}.{$myToken}"])->assertSessionHasErrors('link');
        $this->get('/apply/status')->assertDontSee('Their Shop');
        $this->assertSame($mine->id, MerchantApplications::forKey("{$mine->id}.{$myToken}")?->id);
    }

    /** @return array{Employer, User, Employee} */
    private function secondEmployerInTheSameDistrict(Employer $mine): array
    {
        $other = Employer::create(['district_id' => $mine->district_id, 'name' => 'Second Employer Example', 'monthly_allowance_cents' => 5000, 'staff_count' => 10]);
        $admin = User::factory()->create(['name' => 'Second Hradmin', 'email' => 'second.hr@inbox.test', 'email_verified_at' => now()]);
        OrganizationMembership::ensure($admin, Role::EmployerAdmin, $other);
        EmployerTermsAcceptance::create(['employer_id' => $other->id, 'terms_version' => (string) config('employer_signup.terms_version'),
            'accepted_by_user_id' => $admin->id, 'accepted_by_name' => 'Second Hradmin', 'accepted_by_title' => 'HR Director', 'accepted_at' => now()]);
        $employee = Employee::create(['employer_id' => $other->id, 'display_name' => 'Second Employee Example']);

        return [$other, $admin, $employee];
    }

    private function demoMerchant(): Merchant
    {
        return Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
    }

    /** The "are you sure?" answer, so the confirmation step isn't what stops the request. */
    private function confirmed(string $key = ''): array
    {
        return $key === '' ? [] : ['confirmed' => $key];
    }

    /** Runs $attempts and fails if any table changed (visit bookkeeping aside). */
    private function assertNothingChanges(callable $attempts): void
    {
        $before = $this->snapshot();
        $attempts();
        $after = $this->snapshot();

        foreach ($before as $table => $rows) {
            $this->assertEquals($rows, $after[$table], "{$table} changed.");
        }
    }

    private function snapshot(): array
    {
        $tables = array_diff(array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables()), self::IGNORED_TABLES);

        return collect($tables)->sort()->values()->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy(Schema::hasColumn($table, 'id') ? 'id' : DB::raw('1'))->get()->map(function ($row) use ($table) {
                $row = (array) $row;

                return $table === 'users' ? array_diff_key($row, array_flip(self::IGNORED_USER_COLUMNS)) : $row;
            })->all(),
        ])->all();
    }
}
