<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\AlertEmail;
use App\Models\AdminAuditEvent;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantChangeRequest;
use App\Models\MerchantStatusChange;
use App\Models\User;
use App\Services\Districts\ShopChanges;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesShopChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\TwoTenants;
use Tests\Concerns\UsesAlertFile;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * A sole trader's legal name can be a person's name (ADR 0058). Only the shop
 * itself, its own district's BID admin and the platform admin ever see it, on
 * the pages listed here. Never the public, employees, employers, judges,
 * another district, an alert, or the audit log.
 */
class LegalNamePrivacyTest extends TestCase
{
    use FakesDcAddresses, MakesCorrections, MakesShopChanges, SendsEmail, TwoTenants, UsesAlertFile, UsesFakeStripe;
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    private const NAME = '/Quackenbush|400312345678/i';

    /** Everyone else sees it nowhere. */
    private const SEES_IT = [
        'its merchant' => ['/merchant/details'],
        'its BID admin' => ['/bid-admin/applications/{application}', '/bid-admin/shops/{merchant}'],
        'the platform admin' => ['/admin/shop-checks/{merchant}', '/bid-admin/applications/{application}', '/bid-admin/shops/{merchant}'],
    ];

    /** Every file that reads it. A new one must be a page of the three above, or say here why it never shows it. */
    private const FILES = [
        'app/Console/Commands/PurgeApplications.php' => 'clears it',
        'app/Http/Controllers/Merchant/ShopDetailsController.php' => 'the shop\'s own form',
        'app/Models/Merchant.php' => 'the column', 'app/Models/MerchantApplication.php' => 'the column',
        'app/Services/Districts/ApplicantAnswers.php' => 'the application form', 'app/Services/Districts/Checks/DcLicences.php' => 'compared in memory',
        'app/Services/Districts/MerchantApplications.php' => 'copied to the shop', 'app/Services/Districts/ShopChanges.php' => 'a new name',
        'app/Services/Districts/ShopConfirmations.php' => 'part of a fingerprint', 'resources/views/admin/shop-check.blade.php' => 'platform admin',
        'resources/views/apply/partials/fields.blade.php' => 'the applicant\'s own form', 'resources/views/bid-admin/applications/show.blade.php' => 'hidden from judges',
        'resources/views/bid-admin/shops/show.blade.php' => 'hidden from judges', 'resources/views/merchant/details.blade.php' => 'the shop\'s own page, hidden from judges',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
        $ids = $this->tenantIds('A');
        DB::table('merchants')->where('id', $ids['merchant'])->update(['legal_name' => 'Zebulon Quackenbush', 'licence_number' => '400312345678', 'confirmation_needed_at' => now()]);
        MerchantStatusChange::create(['merchant_id' => $ids['merchant'], 'action' => MerchantStatusChange::WAITING, 'reason' => 'Example: its name changed.']);
        MerchantApplication::whereKey($ids['application'])->update(['legal_name' => 'Zebulon Quackenbush', 'applicant_name' => 'Zebulon Quackenbush', 'applicant_role' => 'owner', 'licence_number' => '400312345678']);
        MerchantChangeRequest::findOrFail($ids['merchantChangeRequest'])->update(['old_details' => ['legal_name' => 'Zebulon Quackenbush'], 'new_details' => ['legal_name' => 'Zeb Quackenbush', 'licence_number' => '400312345678', 'checks' => []]]);
    }

    public function test_only_the_shop_its_bid_and_local_goods_see_it_and_only_on_their_pages(): void
    {
        $people = [
            'the public' => null, 'an employee' => $this->tenantUser('A', Role::Employee), 'an employer' => $this->tenantUser('A', Role::EmployerAdmin),
            'a judge' => $this->signIn(Role::Judge), 'another BID admin' => $this->tenantUser('B', Role::BidAdmin), 'another merchant' => $this->tenantUser('B', Role::Merchant),
            'its merchant' => $this->tenantUser('A', Role::Merchant), 'its BID admin' => $this->tenantUser('A', Role::BidAdmin), 'the platform admin' => $this->signIn(Role::PlatformAdmin),
        ];
        $pages = $this->pages();
        $this->assertGreaterThan(60, count($pages));

        foreach ($people as $who => $user) {
            $seen = [];
            foreach ($pages as $page => $uri) {
                $this->app['auth']->forgetGuards();
                $response = $user instanceof User ? $this->actingAs($user)->get($uri) : $this->get($uri);
                $this->assertLessThan(500, $response->baseResponse->getStatusCode(), "{$page} for {$who}");
                if (preg_match(self::NAME, $this->body($response)) === 1) {
                    $seen[] = $page;
                }
            }
            sort($seen);
            $this->assertSame(self::SEES_IT[$who] ?? [], $seen, $who);
        }
    }

    public function test_it_is_never_in_an_alert_or_the_audit_log(): void
    {
        $this->useAlertFile();
        $this->emailOn();
        config(['alerts.email' => 'alerts.owner@inbox.test']);
        $change = MerchantChangeRequest::findOrFail($this->tenantIds('A')['merchantChangeRequest']);
        app(ShopChanges::class)->decline($change, $this->signIn(Role::PlatformAdmin), 'Example: Zebulon Quackenbush is not on the license.');
        $this->artisan('alerts:check')->assertSuccessful();

        $this->assertGreaterThan(0, AdminAuditEvent::count());
        $mails = Mail::sent(AlertEmail::class);
        $this->assertStringContainsString('shop', strtolower($mails->map(fn (AlertEmail $m) => $m->render())->join(' ')), 'The waiting shop is in the email');
        foreach ($mails as $mail) {
            $this->assertDoesNotMatchRegularExpression(self::NAME, $mail->envelope()->subject.$mail->render());
        }
        foreach (['admin_audit_events', 'alert_emails', 'alert_problems', 'alert_state', 'app_errors', 'email_sends'] as $table) {
            $this->assertDoesNotMatchRegularExpression(self::NAME, (string) json_encode(DB::table($table)->get()), $table);
        }
    }

    public function test_no_other_file_reads_it(): void
    {
        $reads = collect([...File::allFiles(app_path()), ...File::allFiles(resource_path('views'))])
            ->filter(fn ($f) => str_contains($f->getContents(), 'legal_name') || str_contains($f->getContents(), 'legalName'))
            ->map(fn ($f) => str_replace(base_path().'/', '', $f->getPathname()))->sort()->values()->all();
        $this->assertSame(array_keys(self::FILES), $reads);
        $this->assertArrayNotHasKey('legal_name', Merchant::orderBy('id')->firstOrFail()->toArray(), 'Never in JSON by accident');
    }

    /** @return array<string, string> every GET page, CSV and JSON address: with tenant A's own rows where it takes one */
    private function pages(): array
    {
        $ids = array_filter($this->tenantIds('A'));

        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true) && ! str_starts_with($r->uri(), 'sandbox') && ! str_starts_with($r->uri(), '_'))
            ->filter(fn (RoutingRoute $r) => array_diff($r->parameterNames(), array_keys($ids)) === [] || ! str_contains(preg_replace('/\{\w+\?\}/', '', $r->uri()), '{'))
            ->mapWithKeys(fn (RoutingRoute $r) => ['/'.ltrim($r->uri(), '/') => '/'.preg_replace_callback('/\{(\w+)\??\}/',
                fn ($m) => (string) ($m[1] === 'application' && str_contains($r->uri(), 'employer-app') ? $ids['employerApplication'] : ($ids[$m[1]] ?? '')), ltrim($r->uri(), '/'))])->all();
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
    }
}
