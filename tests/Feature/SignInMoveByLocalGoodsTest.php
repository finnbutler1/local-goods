<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Controllers\SignInMoveController;
use App\Mail\ConfirmSignInEmail;
use App\Mail\PasswordResetEmail;
use App\Mail\SignInMovedEmail;
use App\Mail\SignInNoticeEmail;
use App\Models\AdminAuditEvent;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Auth\PaymentProof;
use App\Services\Auth\SignInEmailChanges;
use App\Services\EmployeeLeaving;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Local Goods moves the sign-in of someone who left and can't log in (ADR
 * 0061): HR's word, two payments only they would know, the old address told
 * twice, and 14 days. Any one missing, nothing moves.
 */
class SignInMoveByLocalGoodsTest extends TestCase
{
    use MakesInvitations, PlacesMerchantsInTheDistrict, RefreshDatabase, SeedsOnAFixedDate, SendsEmail;

    private const WORK = 'pat.worker@oldjob.test';

    private const OWN = 'pat@inbox.test';

    private Employee $wallet;

    private User $person;

    private User $hr;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->emailOn();
        $employer = Employer::orderBy('id')->firstOrFail();
        $this->wallet = $employer->employees()->whereNull('user_id')->withCount('redemptions')->get()->sortByDesc('redemptions_count')->first();
        $this->person = User::factory()->role(Role::Employee)->create(['email' => self::WORK, 'name' => 'Pat Worker']);
        $this->wallet->update(['user_id' => $this->person->id]);
        OrganizationMembership::ensure($this->person, Role::Employee, $employer);
        $this->hr = $this->hrAdmin();
        app(EmployeeLeaving::class)->left($this->wallet, $this->hr);
        $this->admin = $this->signIn(Role::PlatformAdmin);
        Mail::fake();
    }

    private function start()
    {
        return $this->actingAs($this->admin)->from(route('admin.sign-in-moves'))->post(route('admin.sign-in-moves.store'), ['sign_in_email' => self::WORK, 'new_email' => self::OWN]);
    }

    private function change(): SignInEmailChange
    {
        return SignInEmailChange::latest('id')->firstOrFail();
    }

    private function openLink(): void
    {
        $this->app['auth']->forgetGuards();
        $link = Mail::sent(ConfirmSignInEmail::class)->last(fn ($m) => $m->hasTo(self::OWN))->link;
        $this->post(route('sign-in-move.open'), ['link' => $link])->assertRedirect(route('sign-in-move.show'));
    }

    /** @return Collection<int, Redemption> */
    private function countable(): Collection
    {
        return $this->wallet->redemptions()->where('status', 'approved')->whereNull('limit_reason')->whereNull('reviewed_at')->doesntHave('decision')->latest()->latest('id')->limit(10)->get();
    }

    /** @param  iterable<Redemption>  $payments */
    private function answers(iterable $payments, array $changes = []): array
    {
        $out = [];
        foreach (collect($payments)->values() as $i => $p) {
            $n = $i + 1;
            $out += ["shop_{$n}" => $p->merchant_id, "day_{$n}" => $p->created_at->copy()->timezone('America/New_York')->toDateString(), "amount_{$n}" => number_format($p->amount_cents / 100, 2, '.', '')];
        }

        return array_merge($out, $changes);
    }

    private function hrSaysYes(): void
    {
        $this->actingAs($this->hr)->post(route('employer.sign-in-moves.confirm', $this->change()))->assertSessionHas('status');
    }

    private function finish()
    {
        return $this->actingAs($this->admin)->post(route('admin.sign-in-moves.complete', $this->change()), ['confirmed' => Confirmations::FINISH_SIGN_IN_MOVE]);
    }

    private function assertNothingMoved(): void
    {
        $me = $this->person->fresh();
        $this->assertSame([self::WORK, null], [$me->email, $me->personal_email]);
        $this->assertNotNull($me->sign_in_email_untrusted_at);
    }

    public function test_the_whole_way(): void
    {
        $this->start()->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertAudited(AuditAction::SignInMove, $this->admin, $this->change(), ['step' => 'started']);
        Mail::assertSent(SignInNoticeEmail::class, fn ($m) => $m->hasTo(self::WORK) && $m->what === SignInNoticeEmail::ASKED);

        // HR gets a yes-or-no question, and nothing about the address, the payments or the wallet.
        $page = $this->actingAs($this->hr)->get(route('employer.people'))->assertOk()->assertSee('Did '.$this->wallet->publicLabel().' work for you and leave?')->getContent();
        $this->assertStringNotContainsString(self::OWN, $page);

        $this->openLink();
        $form = $this->get(route('sign-in-move.show'))->assertOk()->assertSee('You have 3 tries.');
        foreach ([self::WORK, self::OWN, $this->wallet->display_name, $this->wallet->publicLabel(), $this->wallet->employer->name] as $private) {
            $form->assertDontSee($private);
        }
        $this->post(route('sign-in-move.prove'), $this->answers($this->countable()->take(2)))->assertRedirect(route('sign-in-move.show'))->assertSessionHasNoErrors();
        $this->assertSame(PaymentProof::KIND, $this->change()->proof, 'Which proof, never the answer');
        $this->assertNull($this->change()->waits_until);
        $this->finish()->assertSessionHas('error', SignInEmailChanges::NOT_READY);

        $this->hrSaysYes();
        $this->assertTrue($this->change()->waits_until->equalTo($this->change()->notified_at->copy()->addDays(14)));
        Mail::assertSent(SignInNoticeEmail::class, function ($m) {
            $this->assertDoesNotMatchRegularExpression('/https?:|href=|'.preg_quote(self::OWN, '/').'/', $m->render());

            return $m->hasTo(self::WORK) && $m->what === SignInNoticeEmail::WAITING;
        });
        $this->travel(14)->days();
        $this->travel(-5)->minutes();
        $this->finish()->assertSessionHas('error', SignInEmailChanges::NOT_READY);
        $this->assertNothingMoved();

        $this->travel(6)->minutes();
        $this->actingAs($this->admin)->post(route('admin.sign-in-moves.complete', $this->change()))->assertOk()->assertSee('Move this sign-in?');
        $this->assertNothingMoved();
        $this->finish()->assertSessionHas('status');
        $me = $this->person->fresh();
        $this->assertSame([self::OWN, self::OWN, null], [$me->email, $me->personal_email, $me->sign_in_email_untrusted_at]);
        $this->assertSame([[$this->admin->id, 'started'], [$this->hr->id, 'hr-confirmed'], [$this->admin->id, 'finished']],
            AdminAuditEvent::where('action', AuditAction::SignInMove)->orderBy('id')->get()->map(fn ($e) => [$e->actor_user_id, $e->details['step']])->all());
        Mail::assertSent(SignInMovedEmail::class, fn ($m) => $m->hasTo(self::OWN));

        // The person chooses a password from their own address.
        $this->app['auth']->forgetGuards();
        $this->post('/forgot-password', ['email' => self::OWN]);
        Mail::assertSent(PasswordResetEmail::class, fn ($m) => $m->hasTo(self::OWN));
        $this->assertSame(0, AdminAuditEvent::where('details', 'like', '%@%')->count());
    }

    /** The old employer runs it all, from an address of its own: HR's yes is there, the payments aren't. */
    /** The shops to choose from: this person's district, and only those that have taken a payment. */
    public function test_the_shop_list_is_the_shops_that_have_taken_payments_in_their_district(): void
    {
        $this->start();
        $this->hrSaysYes();
        $used = $this->wallet->redemptions()->pluck('merchant_id')->unique();
        $paid = Merchant::whereHas('redemptions', fn ($q) => $q->where('status', Redemption::STATUS_APPROVED))->whereNotIn('id', $used)->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(3, $paid->count());
        [$elsewhere, $suspended, $onlyWaiting] = $paid->all();
        $other = District::create(['name' => 'Other District', 'slug' => 'other-district'] + $this->person->employee->employer->district->only([
            'boundary_geojson', 'boundary_sha256', 'description', 'source_name', 'source_url', 'source_edited_on', 'retrieved_on', 'is_demo']));
        DB::table('merchants')->where('id', $elsewhere->id)->update(['district_id' => $other->id]);
        DB::table('merchants')->where('id', $suspended->id)->update(['suspended_at' => now()]);
        DB::table('redemptions')->where('merchant_id', $onlyWaiting->id)->update(['status' => Redemption::STATUS_UNDER_REVIEW]);
        $new = Merchant::forceCreate(['name' => 'Not Open Yet', 'category' => 'cafe', 'address' => '1 Example St NW', 'is_demo' => true, 'live_at' => null] + $this->inTheDistrict());

        $this->openLink();
        $page = $this->get(route('sign-in-move.show'))->assertOk()->assertSee($suspended->name);
        preg_match_all('/<option value="(\d+)"/', $page->getContent(), $options);
        $shown = collect($options[1])->map(fn ($id) => (int) $id)->unique();
        $this->assertContains($suspended->id, $shown, 'They may have paid there before it was suspended');
        $this->assertSame([], $used->diff($shown)->values()->all(), 'Every shop they can answer with is there');
        $this->assertSame([], $shown->intersect([$elsewhere->id, $onlyWaiting->id, $new->id])->values()->all());

        // One that isn't on the list is refused like any wrong form, and doesn't use up a try.
        [$first, $second] = $this->countable()->take(2)->values();
        foreach ([$elsewhere, $new] as $shop) {
            $this->post(route('sign-in-move.prove'), $this->answers([$first, $second], ['shop_1' => $shop->id]))->assertSessionHasErrors(['shop_1' => 'Choose the shop.']);
        }
        $this->assertSame(0, $this->change()->failed_proofs);
        $this->post(route('sign-in-move.prove'), $this->answers([$first, $second]))->assertRedirect(route('sign-in-move.show'))->assertSessionHas('status');
    }

    /** The last step itself refuses a change that was asked for someone else. */
    public function test_a_change_is_only_ever_written_on_its_own_login(): void
    {
        $this->start();
        $this->hrSaysYes();
        $victim = User::factory()->role(Role::Employee)->create(['email' => 'someone.else@oldjob.test']);
        $finish = new \ReflectionMethod(SignInEmailChanges::class, 'finish');

        $this->assertThrows(fn () => $finish->invoke(app(SignInEmailChanges::class), $victim, $this->change()->id, null, true), InvalidArgumentException::class, SignInEmailChanges::NOT_VALID);
        $this->assertSame(['someone.else@oldjob.test', null], [$victim->fresh()->email, $victim->fresh()->personal_email]);
        $this->assertTrue($this->change()->isOpen());
    }

    public function test_three_wrong_tries_stop_it_and_block_a_new_one(): void
    {
        $this->start();
        $this->hrSaysYes();
        $this->openLink();
        [$first, $second] = $this->countable()->take(2)->values();
        $wrong = [
            $this->answers([$first, $second], ['amount_2' => number_format($second->amount_cents / 100 + 0.01, 2, '.', '')]),
            $this->answers([$first, $second], ['day_1' => '2020-01-01']),
            $this->answers([$first, $first]),   // one payment told twice is one
        ];
        foreach ($wrong as $i => $answers) {
            $this->post(route('sign-in-move.prove'), $answers)->assertRedirect($i < 2 ? route('sign-in-move.show') : route('sign-in-move'));
            $this->assertStringNotContainsString((string) $answers['amount_1'], json_encode(session()->all()), 'Answers are never kept');
        }
        $this->post(route('sign-in-move.prove'), $this->answers([$first, $second]))->assertRedirect(route('sign-in-move'))->assertSessionHas('error', SignInMoveController::OVER);
        $this->assertFalse($this->change()->isOpen());
        $this->travel(29)->days();
        $this->start()->assertSessionHasErrors(['sign_in_email' => SignInEmailChanges::STOPPED_LATELY]);
        $this->assertNothingMoved();
        $this->assertSame(1, SignInEmailChange::count());
    }

    /** Stopping and starting again gives no fresh tries. */
    public function test_wrong_tries_add_up_over_moves(): void
    {
        $this->start();
        $this->openLink();
        $bad = $this->answers($this->countable()->take(2), ['day_1' => '2020-01-01']);
        $this->post(route('sign-in-move.prove'), $bad);
        $this->post(route('sign-in-move.prove'), $bad);
        $this->actingAs($this->admin)->post(route('admin.sign-in-moves.stop', $this->change()))->assertSessionHas('status');
        $this->start()->assertSessionHasNoErrors();
        $this->openLink();
        $this->get(route('sign-in-move.show'))->assertSee('You have one try left.');
        $this->post(route('sign-in-move.prove'), $bad)->assertRedirect(route('sign-in-move'));
        $this->start()->assertSessionHasErrors('sign_in_email');
    }

    /** "A payment you made on Dec 29 has been decided" sits in the work mailbox: such a payment never counts. */
    public function test_a_payment_the_mailbox_was_told_about_proves_nothing(): void
    {
        [$decided, $limited, $plain, $other] = $this->countable()->take(4)->values();
        Redemption::whereKey($decided->id)->update(['reviewed_at' => now(), 'reviewed_by' => 'Fake Reviewer']);
        Redemption::whereKey($limited->id)->update(['limit_reason' => 'payment']);
        $this->start();
        $this->openLink();
        $this->post(route('sign-in-move.prove'), $this->answers([$decided, $plain]))->assertSessionHasErrors('payments');
        $this->post(route('sign-in-move.prove'), $this->answers([$limited, $plain]))->assertSessionHasErrors('payments');
        $this->assertNull($this->change()->proved_at);
        $this->post(route('sign-in-move.prove'), $this->answers([$other, $plain]))->assertSessionHasNoErrors();
        $this->assertNotNull($this->change()->proved_at);
    }

    public function test_fewer_than_two_payments_and_nothing_can_start(): void
    {
        $keep = $this->countable()->first()->id;
        Redemption::where('employee_id', $this->wallet->id)->whereKeyNot($keep)->update(['reviewed_at' => now()]);
        $this->start()->assertSessionHasErrors(['sign_in_email' => SignInEmailChanges::TOO_FEW_PAYMENTS]);
        $this->assertSame(0, SignInEmailChange::count());
        Mail::assertNotSent(ConfirmSignInEmail::class);
        Mail::assertNotSent(SignInNoticeEmail::class);
    }

    public function test_it_needs_hr_a_leaver_and_no_personal_email(): void
    {
        // Proved, but HR never answers: no wait, no move, however long.
        $this->start();
        $this->openLink();
        $this->post(route('sign-in-move.prove'), $this->answers($this->countable()->take(2)));
        $this->travel(40)->days();
        $this->finish()->assertSessionHas('error');
        $this->assertNothingMoved();
        $this->start()->assertSessionHasErrors(['sign_in_email' => SignInEmailChanges::ALREADY_OPEN]);

        // "They're back" ends it, and someone who still works there can't have one.
        app(EmployeeLeaving::class)->back($this->wallet->fresh(), $this->hr);
        $this->assertFalse($this->change()->isOpen());
        $this->start()->assertSessionHasErrors(['sign_in_email' => SignInEmailChanges::NOT_LEFT]);
        app(EmployeeLeaving::class)->left($this->wallet->fresh(), $this->hr);
        $this->person->forceFill(['personal_email' => 'already@inbox.test', 'personal_email_confirmed_at' => now()])->save();
        $this->start()->assertSessionHasErrors(['sign_in_email' => SignInEmailChanges::HAS_PERSONAL]);
        $this->actingAs($this->admin)->post(route('admin.sign-in-moves.store'), ['sign_in_email' => 'no.such@inbox.test', 'new_email' => self::OWN])->assertSessionHasErrors(['sign_in_email' => SignInEmailChanges::NO_WALLET]);
    }

    public function test_the_person_stops_it_from_their_wallet_and_hr_can_say_no(): void
    {
        $this->start();
        $this->hrSaysYes();
        $this->actingAs($this->person->fresh())->get(route('employee.wallet'))->assertOk()->assertSee('Someone asked us to move your sign-in');
        $this->post(route('sign-in-email.stop'))->assertSessionHas('status');
        $this->assertFalse($this->change()->isOpen());

        $this->start()->assertSessionHasNoErrors();
        $this->actingAs($this->hr)->post(route('employer.sign-in-moves.refuse', $this->change()))->assertSessionHas('status');
        $this->assertFalse($this->change()->isOpen());
        $this->assertNothingMoved();
        $this->post(route('employer.sign-in-moves.confirm', $this->change()))->assertSessionHas('error', SignInEmailChanges::NOT_OPEN);
    }

    /** No notice to the old address, no wait: the 14 days only count once it went. */
    public function test_the_wait_starts_only_when_the_old_address_was_told(): void
    {
        $this->start();
        $this->openLink();
        $this->post(route('sign-in-move.prove'), $this->answers($this->countable()->take(2)));
        config(['demo.mail_blocked_domains' => [...config('demo.mail_blocked_domains'), 'oldjob.test']]);
        $this->hrSaysYes();
        $this->assertNull($this->change()->waits_until);
        $this->actingAs($this->admin)->post(route('admin.sign-in-moves.notify', $this->change()))->assertSessionHas('error');
        config(['demo.mail_blocked_domains' => array_diff(config('demo.mail_blocked_domains'), ['oldjob.test'])]);
        $this->post(route('admin.sign-in-moves.notify', $this->change()))->assertSessionHas('status');
        $this->assertNotNull($this->change()->waits_until);
    }

    public function test_only_their_own_hr_answers_and_the_pages_are_closed_to_others(): void
    {
        $this->start();
        $other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 5, 'district_id' => $this->wallet->employer->district_id]);
        $theirHr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($theirHr, Role::EmployerAdmin, $other);
        foreach (['confirm', 'refuse'] as $what) {
            $this->actingAs($theirHr)->post(route('employer.sign-in-moves.'.$what, $this->change()))->assertNotFound();
        }
        $this->actingAs($this->hr)->get(route('admin.sign-in-moves'))->assertForbidden();
        $this->assertTrue($this->change()->isOpen());
        $this->assertNull($this->change()->hr_confirmed_at);

        // The admin's page shows a label, never an address.
        $this->actingAs($this->admin)->get(route('admin.sign-in-moves'))->assertOk()->assertSee($this->wallet->publicLabel())->assertDontSee(self::OWN)->assertDontSee(self::WORK);
        // The signed-out page opens only from the link.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get(route('sign-in-move.show'))->assertRedirect(route('sign-in-move'));
        $this->post(route('sign-in-move.open'), ['link' => $this->change()->id.'.'.str_repeat('a', 48)])->assertRedirect(route('sign-in-move'));
    }
}
