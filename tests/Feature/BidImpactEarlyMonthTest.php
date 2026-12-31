<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Services\BidImpactMetrics;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** January 2: a few people have spent, too few to show this month's total. */
class BidImpactEarlyMonthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_months_total_from_too_few_people_is_not_shown(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00', 'America/New_York'));
        $this->seed(DatabaseSeeder::class);
        $month = app(BidImpactMetrics::class)->for()['this_month'];
        $this->assertGreaterThan(0, $month['spent_cents'], 'Someone has spent');

        $this->signIn(Role::BidAdmin);
        $this->get('/bid-admin/impact')->assertOk()->assertSee('Not shown')->assertSee('too few people')->assertDontSee(Money::format($month['spent_cents']));
    }
}
