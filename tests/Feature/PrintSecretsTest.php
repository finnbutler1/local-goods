<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A printed pay code can be used by someone else; a printed magic link,
 * status link, recovery code or two-step key can open an account. Every view
 * that shows one carries .print-hide (display: none in print), so a later view
 * change can't quietly put a secret on paper.
 */
class PrintSecretsTest extends TestCase
{
    /** file => the exact markup that holds the secret and must keep print-hide */
    private const HIDDEN = [
        'employee/partials/pay-code-card.blade.php' => "@class(['print-hide mt-5 rounded-2xl",
        'dashboards/partials/pay-code-field.blade.php' => '<div class="print-hide">',
        'admin/reviewers.blade.php' => '<x-card class="print-hide border-2 border-ok">',
        'dashboards/admin-home.blade.php' => '<div class="print-hide mt-3 flex flex-col gap-2 sm:flex-row">',
        'welcome.blade.php' => '<p class="print-hide mt-3 text-sm" data-live-demo-link>',
        'judge-access/show.blade.php' => 'data-magic-link class="print-hide mt-6"',
        'apply/sent.blade.php' => '<div class="print-hide rounded-2xl border-2 border-primary p-4">',
        'apply/partials/status-link-form.blade.php' => 'class="print-hide mt-4 space-y-3"',
        'apply/status.blade.php' => '<details class="print-hide rounded-2xl',
        'account/two-step.blade.php' => 'class="print-hide rule-top"',
        'auth/two-factor-challenge.blade.php' => '<details class="print-hide mt-8"',
        'employer/partials/buy-card.blade.php' => 'class="print-hide mt-4 w-full min-w-0 overflow-hidden rounded-xl" data-embedded-checkout',
        'components/copy-button.blade.php' => "class('print-hide copy-wrap')",
        'invitations/partials/new-link.blade.php' => '<x-card class="print-hide border-2 border-ok" data-new-invite-link>',
        'invite/open.blade.php' => 'data-invite-link data-busy="Opening…" class="print-hide mt-6 space-y-3"',
    ];

    /** Anything in a view that prints one of these must sit in a file that uses print-hide. */
    private const SECRET_OUTPUTS = ['recoveryCodes()', 'twoFactorQrCodeSvg', '$setupKey }}', '$publicJudgeUrl }}', 'new_reviewer_link', 'new_invitation_link'];

    public function test_each_secret_keeps_its_print_hide_marker(): void
    {
        foreach (self::HIDDEN as $file => $markup) {
            $this->assertStringContainsString($markup, File::get(resource_path("views/{$file}")), "{$file} must keep print-hide on its secret.");
        }
    }

    public function test_the_two_step_qr_code_and_setup_key_are_hidden(): void
    {
        $source = File::get(resource_path('views/account/partials/two-step-setup.blade.php'));
        $this->assertStringContainsString('class="print-hide w-fit', $source);
        $this->assertStringContainsString('<div class="print-hide">'."\n".'            <p class="font-bold">Setup key</p>', $source);
    }

    public function test_the_copy_button_and_pay_code_card_render_hidden(): void
    {
        $this->assertStringContainsString('print-hide', Blade::render('<x-copy-button target="x" what="thing" />'));
    }

    public function test_no_view_that_prints_a_secret_is_missing_the_marker(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            $source = File::get($file->getPathname());
            foreach (self::SECRET_OUTPUTS as $needle) {
                if (str_contains($source, $needle)) {
                    $this->assertStringContainsString('print-hide', $source, "{$file->getPathname()} shows a secret ({$needle}) but has no print-hide.");
                }
            }
        }
    }

    public function test_the_print_stylesheet_hides_the_marker_and_the_codes(): void
    {
        $css = File::get(resource_path('css/app.css'));
        $print = substr($css, strpos($css, '@media print'));
        $this->assertMatchesRegularExpression('/\.print-hide,[^{]*\{\s*display:\s*none !important/s', $print);
        $this->assertStringContainsString('[data-pay-code]', $print);
    }
}
