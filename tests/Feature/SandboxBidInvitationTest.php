<?php

namespace Tests\Feature;

use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use Database\Seeders\SandboxSecondDistrictSeeder as Second;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * District People inside "Try it yourself" (ADR 0047 step 7): the shared BID
 * admin login invites a merchant's login and an employer's HR admin, in
 * both sandbox districts, to @sandbox.invalid addresses only. Everything
 * lives in the sandbox's file; accepting in the same browser signs the
 * shared session in as the new login and lands on its dashboard.
 */
class SandboxBidInvitationTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
    }

    private function accept(string $link, string $name, string $lands): void
    {
        $this->sandboxPost(route('invite.open'), ['link' => substr($link, strpos($link, '#') + 1)])->assertRedirect(route('invite.show'));
        $this->sandboxGet(route('invite.show'))->assertOk()->assertSee('Name for this made-up login');
        $this->sandboxPost(route('invite.accept'), ['name' => $name])->assertRedirect(route($lands));
        $this->sandboxGet(route($lands))->assertOk();
    }

    public function test_the_bid_admin_invites_a_merchant_login_and_an_hr_admin_in_the_demo_district(): void
    {
        $this->startSandbox();
        $this->switchRole('bid_admin');
        $liveUsers = User::count();

        $page = $this->sandboxGet(route('bid-admin.people'))->assertOk()->assertSee('Make invite link')->assertSee('@sandbox.invalid')->getContent();
        $shop = $this->insideSandbox(fn () => Merchant::approvedAndLive()->whereNull('user_id')->where('name', '!=', config('demo.accounts.merchant.business'))
            ->inDistrict(CurrentOrganization::demoDistrict())->orderBy('id')->firstOrFail());
        $this->assertStringContainsString('>'.e($shop->name).'</option>', $page);

        $this->sandboxPost(route('bid-admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => $shop->id, 'email' => 'owner@example.com'])
            ->assertSessionHasErrorsIn('invite', ['email' => Invitations::SANDBOX_EMAIL]);
        $made = $this->sandboxPost(route('bid-admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => $shop->id, 'email' => 'owner@sandbox.invalid'])
            ->assertRedirect(route('bid-admin.people').'#new-invite-link');
        $this->assertSame(0, Invitation::count(), 'Nothing on the live database');

        $this->accept($made->getSession()->get('new_invitation_link')['url'], 'Ola Owner', 'merchant.dashboard');
        $owner = $this->insideSandbox(fn () => User::where('email', 'owner@sandbox.invalid')->sole());
        $this->assertSame($owner->id, $this->insideSandbox(fn () => $shop->fresh()->user_id));
        $this->sandboxGet(route('merchant.dashboard'))->assertSee($shop->name);

        // Back to the BID admin: an HR admin invite for the demo employer.
        $this->switchRole('bid_admin');
        $employer = $this->insideSandbox(fn () => Employer::inDistrict(CurrentOrganization::demoDistrict())->orderBy('id')->firstOrFail());
        $made = $this->sandboxPost(route('bid-admin.invitations.store'), ['kind' => 'employer_admin', 'employer_id' => $employer->id, 'email' => 'hr.two@sandbox.invalid'])
            ->assertRedirect(route('bid-admin.people').'#new-invite-link');
        $this->accept($made->getSession()->get('new_invitation_link')['url'], 'Hana Two', 'employer.dashboard');
        $hr = $this->insideSandbox(fn () => User::where('email', 'hr.two@sandbox.invalid')->sole());
        $this->assertSame([OrganizationMembership::TYPE_EMPLOYER, $employer->id], $this->insideSandbox(fn () => [
            OrganizationMembership::where('user_id', $hr->id)->sole()->organization_type, OrganizationMembership::where('user_id', $hr->id)->sole()->organization_id]));

        $this->assertSame($liveUsers, User::count(), 'No live login');
    }

    public function test_invites_work_in_the_second_district_and_revoked_links_are_not_valid(): void
    {
        $this->startSandbox();
        $this->switchRole('bid_admin');
        $this->sandboxPost(route('sandbox.district'), ['district' => Second::SLUG])->assertRedirect();

        $page = $this->sandboxGet(route('bid-admin.people'))->assertOk()->getContent();
        $this->assertStringContainsString(Second::EMPLOYER, $page);
        $this->assertStringNotContainsString(config('demo.accounts.employer_admin.business'), $page, 'Only this district\'s employers');

        $employer = $this->insideSandbox(fn () => Employer::where('name', Second::EMPLOYER)->sole());
        $made = $this->sandboxPost(route('bid-admin.invitations.store'), ['kind' => 'employer_admin', 'employer_id' => $employer->id, 'email' => 'lark.hr@sandbox.invalid']);
        $link = $made->getSession()->get('new_invitation_link')['url'];
        $invite = $this->insideSandbox(fn () => Invitation::where('email', 'lark.hr@sandbox.invalid')->sole());

        $this->sandboxPost(route('bid-admin.invitations.revoke', $invite), ['confirmed' => Confirmations::REVOKE_INVITATION])->assertRedirect();
        $this->sandboxPost(route('invite.open'), ['link' => substr($link, strpos($link, '#') + 1)])->assertNotFound()->assertSee("This invite link isn't valid.");
    }

    public function test_districts_add_is_not_a_page_anywhere(): void
    {
        $this->assertFalse(collect(app('router')->getRoutes())->contains(fn ($r) => str_contains($r->uri(), 'districts/add') || str_contains((string) $r->getName(), 'districts.add')));
    }
}
