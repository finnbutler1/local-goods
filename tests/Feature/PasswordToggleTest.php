<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every password field has a Show/Hide button (<x-password-input>). It is a
 * real button named by its visible text, controls the field, and has a polite
 * status line; the field itself keeps its name and autocomplete.
 */
class PasswordToggleTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, list<array{string, string}>}> page => [id, autocomplete] */
    public static function pages(): array
    {
        return [
            'login' => ['/login', [['password', 'current-password']]],
            'confirm password' => ['/user/confirm-password', [['password', 'current-password']]],
            'reset password' => ['/reset-password/not-a-real-token?email=a@example.test', [['password', 'new-password'], ['password_confirmation', 'new-password']]],
            'account' => ['/account', [['current_password', 'current-password'], ['password', 'new-password'], ['password_confirmation', 'new-password'], ['other_devices_password', 'current-password']]],
        ];
    }

    /** @param list<array{string, string}> $fields */
    #[DataProvider('pages')]
    public function test_every_password_input_has_a_toggle(string $url, array $fields): void
    {
        $user = User::factory()->role(Role::PlatformAdmin)->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        if (str_starts_with($url, '/login') || str_starts_with($url, '/reset-password')) {
            auth()->logout();
        }

        $html = $this->get($url)->assertOk()->getContent();

        $doc = new \DOMDocument;
        @$doc->loadHTML($html);
        $xpath = new \DOMXPath($doc);
        $inputs = $xpath->query('//input[@type="password"]');
        $this->assertSame(count($fields), $inputs->length);

        foreach ($fields as [$id, $autocomplete]) {
            $input = $xpath->query('//input[@type="password"][@id="'.$id.'"]')->item(0);
            $this->assertNotNull($input, $id);
            $this->assertSame($id, $input->getAttribute('name'));
            $this->assertSame($autocomplete, $input->getAttribute('autocomplete'));

            $buttons = $xpath->query('//button[@data-password-toggle][@aria-controls="'.$id.'"]');
            $this->assertSame(1, $buttons->length, "{$id} needs exactly one toggle");
            $button = $buttons->item(0);
            $this->assertSame('button', $button->getAttribute('type'));
            $this->assertFalse($button->hasAttribute('aria-pressed'));
            $this->assertFalse($button->hasAttribute('aria-label'));
            $this->assertSame('Show password', trim(preg_replace('/\s+/', ' ', $button->textContent)));
            $this->assertSame('Show', trim($xpath->query('.//*[@data-password-word]', $button)->item(0)->textContent));
            $this->assertSame(1, $xpath->query('//*[@id="'.$id.'-visibility"][@role="status"][@aria-live="polite"]')->length);
        }
    }

    public function test_no_view_writes_a_bare_password_input(): void
    {
        $offenders = [];
        foreach ((new Finder)->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            if ($file->getFilename() !== 'password-input.blade.php' && preg_match('/type=["\']?password/i', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Use <x-password-input> so the field gets its Show/Hide button.');
    }

    public function test_the_button_is_hidden_until_javascript_runs(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression('/\.password-toggle\s*\{\s*display:\s*none;/', $css);
        $this->assertMatchesRegularExpression('/\.js \.password-toggle\s*\{\s*display:\s*inline-flex;/', $css);
    }
}
