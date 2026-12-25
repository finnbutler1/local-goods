<?php

namespace Tests\Feature;

use App\Models\EmployerApplication;
use App\Models\FormSubmission;
use App\Models\MerchantApplication;
use App\Services\Forms\FormSubmissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/** The two forms only a sandbox has, sent twice from their real pages (ADR 0052). All of it stays in the sandbox's own file. */
class SandboxDoubleSubmitTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesEmployerApplications, RefreshDatabase, SubmitsRealForms, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $this->fakeDcAddresses();
    }

    public static function forms(): array
    {
        return ['shop' => ['sandbox.apply', MerchantApplication::class], 'employer' => ['sandbox.employers.apply', EmployerApplication::class]];
    }

    #[DataProvider('forms')]
    public function test_a_sandbox_application_sent_twice_is_one_application(string $page, string $model): void
    {
        $this->seed();
        $this->startSandbox();
        $this->switchRole('bid_admin');
        $count = fn () => $this->insideSandbox(fn () => $model::count());
        $before = $count();
        $to = route($page.'.store');
        $form = self::formIn($this->sandboxGet(route($page))->assertOk()->getContent(), $to)
            + ($page === 'sandbox.apply' ? $this->applicationData() : $this->employerApplicationData()) + ['prototype' => '1', 'authority' => '1'];
        unset($form['contact_email']);

        $first = $this->sandboxPost($to, $form)->assertSessionHasNoErrors();
        $second = $this->sandboxPost($to, $form)->assertSessionHasNoErrors();
        $this->assertSame([1, $first->status()], [$count() - $before, $second->status()]);

        $this->sandboxPost($to, array_diff_key($form, ['request_key' => 1]))->assertSessionHas('error', FormSubmissions::NO_KEY);
        $this->assertSame(1, $count() - $before);
        $this->assertSame(0, FormSubmission::count(), 'Nothing on the live side');
    }
}
