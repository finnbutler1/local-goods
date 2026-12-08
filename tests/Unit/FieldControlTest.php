<?php

namespace Tests\Unit;

use App\Support\FieldControl;
use Illuminate\Contracts\Debug\ExceptionHandler;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FieldControlTest extends TestCase
{
    /** @return array<string, array{string, bool, ?string}> slot, has hint, error */
    public static function slots(): array
    {
        return [
            'plain input, error and hint' => ['<input id="email" name="email" type="email" required class="a b">', true, 'Bad.'],
            'input, error only' => ['<input id="email" name="email" type="email">', false, 'Bad.'],
            'input, hint only' => ['<input id="email" name="email" type="email">', true, null],
            'input, nothing to say' => ['<input id="email" name="email" type="email">', false, null],
            'self-closing' => ['<input id="email" name="email" />', true, 'Bad.'],
            'greater-than inside a value' => ['<input id="email" name="email" placeholder="a > b" value=\'x > "y"\'>', true, 'Bad.'],
            'multi-line tag' => ["<input\n   id=\"email\"\n   name=\"email\"\n   required\n>", true, 'Bad.'],
            'unquoted values and bare flags' => ['<input id=email name=email disabled autofocus>', false, 'Bad.'],
            'textarea with text' => ['<textarea id="email" name="email" rows="2">Hello <b>there</b> & more</textarea>', true, 'Bad.'],
            'select with options' => ['<select id="email" name="email"><option value="1" selected>One</option><option>Two</option></select>', true, 'Bad.'],
            'hand-written attributes are replaced' => ['<input id="email" aria-invalid="true" aria-describedby="email-hint email-error" name="email">', true, 'Bad.'],
            'stale hand-written invalid is removed' => ['<input id="email" aria-invalid=\'true\' aria-describedby="email-error" name="email">', false, null],
            'custom ids are kept' => ['<input id="email" aria-describedby="note-1 email-hint" name="email">', true, 'Bad.'],
            'password input with its Show/Hide button' => ['<div data-password-field><input id="email" name="email" type="password"><button type="button" data-password-toggle aria-controls="email"><svg aria-hidden="true"></svg><span>Show</span></button><span id="email-visibility" role="status"></span></div>', true, 'Bad.'],
            'user data in the error is not written to the tag' => ['<input id="email" name="email">', true, '"><script>alert(1)</script>'],
        ];
    }

    /** Everything except the two attributes, so two tags can be compared. */
    private static function withoutTheTwo(string $html): string
    {
        $html = preg_replace('/\s+aria-invalid\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/', '', $html);
        $html = preg_replace('/\s+aria-describedby\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/', '', $html);

        return preg_replace('/\s+(?=\/?>)/', '', $html);
    }

    #[DataProvider('slots')]
    public function test_only_aria_invalid_and_aria_describedby_change(string $slot, bool $hasHint, ?string $error): void
    {
        $out = FieldControl::apply($slot, 'email', $hasHint, $error);

        $this->assertSame(self::withoutTheTwo($slot), self::withoutTheTwo($out));
    }

    public function test_an_error_sets_both_attributes_and_hint_and_error_ids(): void
    {
        $out = FieldControl::apply('<input id="email" name="email">', 'email', true, 'Bad.');

        $this->assertStringContainsString('aria-invalid="true"', $out);
        $this->assertStringContainsString('aria-describedby="email-hint email-error"', $out);
    }

    public function test_no_error_means_no_aria_invalid_and_no_error_id(): void
    {
        $out = FieldControl::apply('<input id="email" aria-invalid="true" aria-describedby="email-error" name="email">', 'email', true, null);

        $this->assertStringNotContainsString('aria-invalid', $out);
        $this->assertStringContainsString('aria-describedby="email-hint"', $out);
        $this->assertStringNotContainsString('email-error', $out);
    }

    public function test_a_slot_with_nothing_to_wire_comes_back_byte_for_byte(): void
    {
        $slot = "<input  id=\"email\"\n name=\"email\" >";

        $this->assertSame($slot, FieldControl::apply($slot, 'email', false, null));
    }

    public function test_custom_ids_are_kept_and_nothing_is_repeated(): void
    {
        $out = FieldControl::apply('<input id="email" aria-describedby="note-1 email-hint" name="email">', 'email', true, 'Bad.');

        $this->assertStringContainsString('aria-describedby="note-1 email-hint email-error"', $out);
    }

    public function test_values_it_writes_are_escaped(): void
    {
        // The error text is never written into the tag, and an id that needs
        // escaping is escaped.
        $out = FieldControl::apply('<input id="a&quot;b" name="x">', 'a"b', true, '"><script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $out);
        $this->assertStringContainsString('aria-describedby="a&quot;b-hint a&quot;b-error"', $out);
    }

    public function test_a_textarea_keeps_its_text(): void
    {
        $out = FieldControl::apply('<textarea id="email" name="email">a > b</textarea>', 'email', false, 'Bad.');

        $this->assertStringEndsWith('>a > b</textarea>', $out);
    }

    /** @return array<string, array{string}> */
    public static function slotsItRefuses(): array
    {
        return [
            'two controls' => ['<input id="email" name="a"><input id="email" name="b">'],
            'an input and a select' => ['<input id="email"><select id="other"></select>'],
            'no control' => ['<p>Nothing here</p>'],
            'tag never closed' => ['<input id="email" name="a"'],
            'quote never closed' => ['<input id="email" value="oops>'],
            'a stray quote' => ['<input id="email" "oops">'],
            'wrong id' => ['<input id="other" name="a">'],
            'no id' => ['<input name="a">'],
        ];
    }

    #[DataProvider('slotsItRefuses')]
    public function test_it_fails_loudly_outside_production(string $slot): void
    {
        $this->expectException(LogicException::class);

        FieldControl::apply($slot, 'email', true, 'Bad.');
    }

    #[DataProvider('slotsItRefuses')]
    public function test_in_production_it_reports_and_returns_the_slot_unchanged(string $slot): void
    {
        $this->app['env'] = 'production';
        $reported = [];
        $this->app->instance(ExceptionHandler::class, new class($reported) implements ExceptionHandler
        {
            public function __construct(public array &$seen) {}

            public function report(\Throwable $e): void
            {
                $this->seen[] = $e;
            }

            public function shouldReport(\Throwable $e): bool
            {
                return true;
            }

            public function render($request, \Throwable $e)
            {
                return response('');
            }

            public function renderForConsole($output, \Throwable $e): void {}
        });

        $this->assertSame($slot, FieldControl::apply($slot, 'email', true, 'Bad.'));
        $this->assertCount(1, $reported);
    }
}
