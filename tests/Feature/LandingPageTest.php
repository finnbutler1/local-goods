<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Services\BidImpactMetrics;
use App\Support\DemoRequestLink;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\IgnoresRandomCodes;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use IgnoresRandomCodes, RefreshDatabase;

    public function test_landing_page_shows_headline_and_demo_links(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('You work here.')
            ->assertSee('Spend here.')
            ->assertSee('See the AI eval results')
            ->assertDontSee('/demo/')
            ->assertSee('All businesses, people, and transactions are fictional.')
            ->assertDontSee('public records');
    }

    public function test_landing_copy_does_not_rule_out_a_future_card(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertDontSee('No cards to issue')
            ->assertDontSee('The phone is the card')
            ->assertSee('One dashboard to fund the credits')
            ->assertSee('Staff spend them from the app on their phone.');
    }

    public function test_hero_has_demo_request_and_log_in_actions(): void
    {
        $html = $this->get('/')
            ->assertSee('Request a demo')
            ->assertSee(e(DemoRequestLink::url()), false)
            ->assertSee('id="request-demo"', false)
            ->getContent();

        $this->assertMatchesRegularExpression('#<a href="'.preg_quote(route('login'), '#').'"[^>]*>\s*Log in\s*</a>#', $html);
    }

    /**
     * District-neutral wording (ADR 0047 step 7, approved by Finn): the page
     * speaks to employers in DC's business improvement districts, says the
     * demo is set in the Golden Triangle, and never implies the Golden
     * Triangle BID is a partner.
     */
    public function test_the_public_copy_is_district_neutral(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $text = preg_replace('/\\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));

        $this->assertStringContainsString("For employers in DC's business improvement districts · demo set in the Golden Triangle", $text);
        $this->assertStringContainsString('For business improvement districts', $text);
        $this->assertStringContainsString('<meta name="description" content="Spend where you work. Local Goods lets employers in Washington, DC\'s business improvement districts give staff credits that only work at independent shops and services nearby, so the neighborhood they work in benefits from their daily presence (the demo is set in the Golden Triangle).">', $html);
        $this->assertStringNotContainsString('employers in the Golden Triangle', $html);
        $this->assertStringNotContainsString("DC's Golden Triangle give", html_entity_decode($html, ENT_QUOTES));
        $this->assertStringNotContainsString('For the Golden Triangle', $text);
        $this->assertStringContainsString('Not affiliated with the Golden Triangle BID.', $text);
    }

    public function test_the_mission_leads_the_page(): void
    {
        $html = $this->get('/')->assertOk()
            ->assertSee('<title>Local Goods: You work here. Spend here.</title>', false)
            ->assertSeeInOrder(['id="hero-heading"', 'id="problem-heading"', 'id="how-heading"', 'id="why-heading"'], false)
            ->assertSeeInOrder(['id="gain-district"', 'id="gain-employers"', 'id="gain-merchants"', 'id="gain-employees"', 'id="gain-bid"'], false)
            ->getContent();
        $text = preg_replace('/\\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));

        foreach ([
            'You work here. Spend here.',
            "At 6 p.m., downtown's workers head home, and their spending goes with them. Local Goods gives employees credits that only work at independent local businesses, so the district your company calls home gets livelier.",
            'A working prototype: payments run on Stripe in test mode, and every person and business in the demo is fictional.',
            'The commute-desk-commute loop',
            "That loop comes from how office work is set up, and the people in it aren't to blame.",
            'Everyone gains. The district gains most.',
            'A livelier neighborhood can make an office easier to recruit to, easier to stay at and more worth coming in to; a pilot would measure how much.',
            'The AI flags; people decide anything it holds.',
        ] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        $this->assertStringNotContainsString('What Local Goods is', $text);

        $hero = str($html)->after('aria-labelledby="hero-heading"')->before('</section>')->toString();
        $this->assertDoesNotMatchRegularExpression('/\\b3\\s?x\\b|3×|multiplier/i', strip_tags($hero));
    }

    public function test_the_3x_line_sits_in_its_labelled_box_after_the_mission(): void
    {
        $html = $this->get('/')->getContent();
        $box = str($html)->after('data-recirculation-evidence')->before('</aside>')->toString();
        $text = preg_replace('/\\s+/', ' ', html_entity_decode(strip_tags($box)));

        foreach ([
            'Estimate from an outside study, not measured by Local Goods',
            'Money spent at independent local businesses tends to recirculate roughly 3x more in the local economy than money spent at chains, an effect often called the local multiplier.',
            'recirculated 52.3% of their revenue locally, against 15.8% for chains: about 3.3 times as much.',
            'Local Goods has not measured this in the Golden Triangle. Real results will be measured in a pilot.',
            'Source: Civic Economics, “Indie Impact Study Series: National Summary Report” (with the American Booksellers Association), data from 2011–2012, 134 businesses in 10 U.S. communities, none in DC.',
        ] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        $this->assertSame(1, substr_count(strip_tags($html), 'roughly 3x'));
        $this->assertSame(1, substr_count(strip_tags($html), 'local multiplier'));
        $this->assertGreaterThan(strpos($html, 'id="gain-bid"'), strpos($html, 'data-recirculation-evidence'));
    }

    public function test_trust_section_quotes_the_saved_eval_headline(): void
    {
        $path = sys_get_temp_dir().'/landing-eval-'.uniqid().'.json';
        file_put_contents($path, json_encode(['headline' => [
            'text' => 'Caught 9 of 12 suspicious cases; 9 of 10 holds were suspicious.',
            'sample' => 'Measured on 30 unseen cases, 12 of them labeled suspicious by a person, with the current prompt.',
        ]]));
        config(['fraud.eval_latest_path' => $path]);

        try {
            $this->get('/')
                ->assertSee('Caught 9 of 12 suspicious cases; 9 of 10 holds were suspicious.')
                ->assertSee('12 of them labeled suspicious by a person')
                ->assertSee('href="'.route('eval').'"', false)
                ->assertSee('fails closed')
                ->assertSee('A held redemption is never approved automatically; it waits for review by the BID');
        } finally {
            unlink($path);
        }
    }

    public function test_trust_section_says_so_when_there_are_no_eval_results(): void
    {
        config(['fraud.eval_latest_path' => sys_get_temp_dir().'/missing-'.uniqid().'.json']);

        $this->get('/')->assertOk()->assertSee('Eval results not yet published.');
    }

    public function test_impact_is_one_labeled_illustrative_scenario_with_visible_arithmetic(): void
    {
        $this->get('/')
            ->assertSee('Illustrative scenario')
            ->assertSeeInOrder(['2,000', 'employees', '×', '$50', 'per month', '×', '12', 'months', '=', '$1.2M', 'a year'])
            ->assertSee('$1.2M a year spent at independent district businesses')
            ->assertDontSee('of employees redeeming')
            ->assertDontSee('neighborhood visits per employee')
            ->assertDontSee('independent merchants accepting credits');
    }

    public function test_footer_states_the_contest_and_non_affiliation(): void
    {
        $this->get('/')
            ->assertSee('Demonstration project for the CUA Busch School AI Vibe Coding Contest.')
            ->assertSee('Not affiliated with the Golden Triangle BID.');
    }

    public function test_stripe_is_described_as_test_mode_neither_missing_nor_live(): void
    {
        // Stripe Connect is built, in test mode only (ADR 0015).
        $this->get('/')->assertOk()
            ->assertSee('Payments and merchant payouts run on Stripe in test mode: real Stripe transactions, no real money.')
            ->assertDontSee('later build')
            ->assertDontSee('paid out directly');
    }

    public function test_impact_strip_shows_the_ledger_totals_labelled_as_fictional_demo_data(): void
    {
        $this->seed(DatabaseSeeder::class);
        $totals = app(BidImpactMetrics::class)->totals();
        // Net of completed refunds (ADR 0028; the seed has one): merchant_refunded lines are negative.
        $this->assertSame((int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)->sum('amount_cents') + (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_MERCHANT_REFUNDED)->sum('amount_cents'), $totals['spent_cents']);

        $html = $this->get('/')
            ->assertSee('The demo program so far')
            ->assertSee('Demo data: all people and transactions are fictional.')
            ->assertSeeInOrder([
                'Spent at independent merchants', Money::format($totals['spent_cents']),
                'Merchants reached', (string) $totals['merchants'],
                'Employees who spent', (string) $totals['employees'],
                'Employers whose staff spent', (string) $totals['employers'],
            ])
            ->getContent();

        // The strip is measured demo data; the outside estimate stays in its own labelled box.
        $strip = str($html)->after('data-demo-totals')->before('</section>')->toString();
        $this->assertDoesNotMatchRegularExpression('/\\b3\\s?x\\b|3×|multiplier/i', strip_tags($strip));
    }

    public function test_impact_strip_names_no_merchant_or_real_candidate_to_logged_out_visitors(): void
    {
        $this->seed(DatabaseSeeder::class);
        $strip = str($this->get('/')->getContent())->after('data-demo-totals')->before('</section>')->toString();

        foreach (DB::table('merchants')->pluck('name') as $name) {
            $this->assertStringNotContainsString(e($name), $strip);
        }
        $this->assertSame([], $this->candidatesNamedIn($this->get('/')->getContent()), 'Real candidates must not be on the public page');
        $this->get('/')->assertDontSee('public records');
    }

    /** The check above, on a page that does name one: found wherever it is, and never by chance in a random code. */
    public function test_a_real_candidate_would_be_found_anywhere_on_the_page_but_not_in_a_random_code(): void
    {
        $page = $this->get('/')->getContent();
        $this->assertMatchesRegularExpression('~nonce="[A-Za-z0-9]{32,}"~', $page, 'The page has a random code to ignore');

        $all = array_column($this->candidates(), 1, 0);
        uasort($all, fn ($a, $b) => strlen($a) <=> strlen($b));
        foreach ([array_key_first($all), array_key_last($all)] as $id) {   // the shortest name, and the longest
            $name = $all[$id];
            foreach ([
                'text' => '<p>'.e($name).'</p>',
                'text, in capitals' => '<p>'.e(mb_strtoupper($name)).'</p>',
                'text, not escaped' => '<p>'.$name.'</p>',
                'text, across a tag' => '<p>'.e(mb_substr($name, 0, 1)).'<b>'.e(mb_substr($name, 1)).'</b></p>',
                'an attribute' => '<img alt="'.e($name).'">',
                'a comment' => '<!-- '.e($name).' -->',
                'a script' => '<script nonce="'.str_repeat('0', 40).'">const shop = '.json_encode($name).';</script>',
                'a nonce that is no code' => '<script nonce="'.e($name).'"></script>',
                'a hidden field' => '<input type="hidden" name="shop" value="'.e($name).'">',
            ] as $where => $html) {
                $this->assertContains($id, $this->candidatesNamedIn(str_replace('</body>', $html.'</body>', $page)), "{$id} in {$where}");
            }
        }

        // The shortest name, by chance inside each kind of random code.
        $code = fn (int $length) => str_pad('0'.$all[array_key_first($all)], $length, '0');
        $this->assertMatchesRegularExpression('~^[A-Za-z0-9]{40}$~', $code(40));
        $this->assertSame([], $this->candidatesNamedIn(str_replace('</body>', '<script nonce="'.$code(40).'"></script><input type="hidden" name="_token" value="'.$code(40).'">'
            .'<input type="hidden" name="request_key" value="'.Str::uuid().'.1800000000.'.$code(64).'"><div data-csrf="'.$code(40).'"></div></body>', $page)));
    }

    /** @return list<array<int, string>> the real candidates: id, name, … */
    private function candidates(): array
    {
        return array_slice(array_map('str_getcsv', file(base_path('data/merchant_candidates.csv'), FILE_IGNORE_NEW_LINES)), 1);
    }

    /**
     * The ids (never the names) of the real candidates named on a page: in its
     * whole source without the random codes, and in the text a person reads.
     *
     * @return list<string>
     */
    private function candidatesNamedIn(string $html): array
    {
        $source = $this->withoutRandomCodes($html);
        $text = strip_tags($source);
        $page = mb_strtolower($source."\n".html_entity_decode($source, ENT_QUOTES)."\n".html_entity_decode($text, ENT_QUOTES)."\n".stripslashes($source));

        return array_values(array_map(fn (array $row) => $row[0], array_filter($this->candidates(),
            fn (array $row) => str_contains($page, mb_strtolower($row[1])) || str_contains($page, mb_strtolower(e($row[1]))))));
    }

    public function test_impact_strip_has_an_empty_state(): void
    {
        $this->get('/')->assertOk()->assertSee('No cleared redemptions yet.');
    }
}
