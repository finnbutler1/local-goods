<?php

namespace Tests\Feature;

use App\Http\Controllers\Districts\ApplyController;
use App\Models\District;
use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * Apply to join chooses its district (ADR 0047 step 9). Live today has one
 * open district (the Golden Triangle), so the page shows no choice and
 * looks as it did; with two open it asks; a closed or made-up district is
 * refused; an address DC finds outside the district saves nothing; not
 * found or DC down saves as before; with none open, nothing is saved.
 */
class MerchantApplyDistrictTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use MakesEmployerApplications;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
    }

    /** @return array<string, string> */
    private function form(array $overrides = []): array
    {
        return [...$this->applicationData(), 'prototype' => '1', ...$overrides];
    }

    private function sent(): int
    {
        return MerchantApplication::where('is_sample', false)->count();
    }

    /** @return list<string> the form's field names, in order */
    private function fieldNames(string $html): array
    {
        preg_match('#<form method="POST" action="'.preg_quote(route('apply.store'), '#').'".*?</form>#s', $html, $form);
        preg_match_all('#<(?:input|select|textarea)[^>]*\bname="([^"]+)"#', $form[0], $names);

        return $names[1];
    }

    public function test_with_one_open_district_the_page_shows_no_choice_and_looks_as_before(): void
    {
        $html = $this->get('/apply')->assertOk()
            ->assertSee('Independent shops in the '.District::default()->name)
            ->assertDontSee('id="apply-district_id"', false)
            ->assertDontSee('data-no-open-districts', false)
            ->getContent();

        $this->assertSame(['_token', 'request_key', 'district_id', 'business_name', 'legal_name', 'same_name', 'licence_number', 'no_licence', 'address', 'category',
            'applicant_name', 'applicant_role', 'applicant_role', 'contact_email', 'phone', 'location_count', 'is_franchise', 'is_franchise', 'outside_control', 'outside_control', 'dc_area_based', 'dc_area_based',
            'independence_answer', 'statement', 'website', 'prototype'],
            array_values(array_filter($this->fieldNames($html), fn ($n) => ! str_starts_with($n, 'terms'))));
        $this->assertStringContainsString('<input type="hidden" name="district_id" value="'.District::default()->id.'">', $html);
    }

    public function test_an_application_lands_in_the_one_open_district_even_from_a_form_without_the_field(): void
    {
        $this->post('/apply', $this->form())->assertOk()->assertSee('Save this private link now');
        $this->post('/apply', $this->form(['contact_email' => 'second@example.com', 'district_id' => District::default()->id]))->assertOk();

        $this->assertSame([District::default()->id], MerchantApplication::where('is_sample', false)->pluck('district_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
    }

    public function test_with_two_open_districts_the_shop_chooses_and_lands_in_its_choice(): void
    {
        $real = $this->realDistrict(open: false, slug: 'gt-shops');
        $real->forceFill(['merchant_applications_opened_at' => now()])->save();

        $this->get('/apply')->assertOk()
            ->assertSee('Independent shops in DC&#039;s business improvement districts', false)
            ->assertSee('id="apply-district_id"', false)
            ->assertSee('<option value="'.$real->id.'"', false)
            ->assertSee('<option value="'.District::default()->id.'"', false);

        $this->from('/apply')->post('/apply', $this->form(['district_id' => '']))
            ->assertSessionHasErrors(['district_id' => 'Choose the district your shop is in.']);
        $this->post('/apply', $this->form(['district_id' => $real->id]))->assertOk()->assertSee('Save this private link now');

        $application = MerchantApplication::where('is_sample', false)->sole();
        $this->assertSame($real->id, (int) $application->district_id);
    }

    public function test_a_closed_or_made_up_district_is_refused_and_nothing_is_saved(): void
    {
        $closed = $this->realDistrict(open: false, slug: 'gt-closed');

        foreach ([$closed->id, 999999, 'golden-triangle'] as $tampered) {
            $this->from('/apply')->post('/apply', $this->form(['district_id' => $tampered]))
                ->assertRedirect('/apply')->assertSessionHasErrors('district_id');
        }
        $this->assertSame(0, $this->sent());
    }

    public function test_the_service_refuses_a_closed_district_too(): void
    {
        $closed = $this->realDistrict(open: false, slug: 'gt-closed2');

        try {
            app(MerchantApplications::class)->applyFromForm($this->applicationData(), $closed);
            $this->fail('A closed district should be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(MerchantApplications::DISTRICT_CLOSED, $e->getMessage());
        }
        $this->assertSame(0, $this->sent());
    }

    public function test_an_address_outside_the_district_saves_nothing(): void
    {
        $this->from('/apply')->post('/apply', $this->form(['address' => '50 Massachusetts Ave NE']))
            ->assertRedirect('/apply')->assertSessionHasErrors(['address' => MerchantApplications::OUTSIDE]);

        $this->assertSame(0, $this->sent());
    }

    public function test_not_found_or_dc_down_still_saves_as_before(): void
    {
        $this->post('/apply', $this->form(['address' => '999 Nowhere St NW']))->assertOk()->assertSee('Save this private link now');

        $this->fakeDcAddresses(down: true);
        $this->post('/apply', $this->form(['address' => '1100 Connecticut Ave NW', 'contact_email' => 'second@example.com']))->assertOk()->assertSee('Save this private link now');

        $this->assertSame(2, $this->sent());
        $this->assertSame([MerchantApplication::APPLIED], MerchantApplication::where('is_sample', false)->pluck('status')->unique()->values()->all());
        $this->assertSame(0, MerchantApplication::where('is_sample', false)->whereNotNull('matched_address')->count(), 'The submit lookup isn\'t stored on the application');
    }

    public function test_with_no_open_district_the_page_says_so_and_nothing_is_saved(): void
    {
        District::query()->update(['merchant_applications_opened_at' => null]);

        $this->get('/apply')->assertOk()->assertSee('data-no-open-districts', false)->assertSee(ApplyController::NONE_OPEN)
            ->assertDontSee('Send my application');
        $this->post('/apply', $this->form(['district_id' => District::default()->id]))->assertOk()->assertSee(ApplyController::NONE_OPEN);

        $this->assertSame(0, $this->sent());
    }
}
