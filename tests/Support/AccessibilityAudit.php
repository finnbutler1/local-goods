<?php

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Static accessibility checks on a rendered page: the things a test can
 * judge from the HTML alone (labels, alt text, names, ids, landmarks).
 * Contrast, focus visibility and layout need a browser; see
 * docs/accessibility.md for how those were checked.
 */
class AccessibilityAudit
{
    private DOMXPath $xpath;

    /** @var array<string, int> */
    private array $ids = [];

    private function __construct(private DOMDocument $doc)
    {
        $this->xpath = new DOMXPath($doc);
        foreach ($this->xpath->query('//*[@id]') as $el) {
            $id = $el->getAttribute('id');
            $this->ids[$id] = ($this->ids[$id] ?? 0) + 1;
        }
    }

    /** @return list<string> Every problem found, empty when the page passes. */
    public static function problems(string $html): array
    {
        $doc = new DOMDocument;
        // libxml doesn't know HTML5 tags (main, dialog, svg…); those warnings are noise.
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return (new self($doc))->run();
    }

    /** @return list<string> */
    private function run(): array
    {
        $problems = [];
        $add = function (string $message, ?DOMNode $node = null) use (&$problems) {
            $problems[] = $node instanceof DOMElement ? "{$message}: ".$this->describe($node) : $message;
        };

        if (trim((string) $this->first('//html')?->getAttribute('lang')) === '') {
            $add('<html> has no lang');
        }
        if (trim((string) $this->first('//title')?->textContent) === '') {
            $add('page has no <title>');
        }
        if ($this->xpath->query('//main')->length !== 1) {
            $add('page should have exactly one <main>');
        }
        if (($h1 = $this->xpath->query('//h1')->length) !== 1) {
            $add("page should have exactly one <h1>, has {$h1}");
        }

        foreach ($this->ids as $id => $count) {
            if ($count > 1) {
                $add("id \"{$id}\" is used {$count} times");
            }
        }

        foreach ($this->xpath->query('//*[@aria-describedby or @aria-labelledby or @aria-controls]') as $el) {
            foreach (['aria-describedby', 'aria-labelledby', 'aria-controls'] as $attr) {
                foreach (preg_split('/\s+/', trim($el->getAttribute($attr)), -1, PREG_SPLIT_NO_EMPTY) as $ref) {
                    if (! isset($this->ids[$ref])) {
                        $add("{$attr} points at missing id \"{$ref}\"", $el);
                    }
                }
            }
        }

        foreach ($this->xpath->query('//*[@tabindex]') as $el) {
            if ((int) $el->getAttribute('tabindex') > 0) {
                $add('positive tabindex changes the tab order', $el);
            }
        }

        foreach ($this->xpath->query('//img') as $img) {
            if (! $img->hasAttribute('alt')) {
                $add('<img> has no alt', $img);
            }
        }

        foreach ($this->xpath->query('//input[not(@type="hidden") and not(@type="submit") and not(@type="button") and not(@type="reset")] | //select | //textarea') as $control) {
            if (! $this->controlHasLabel($control)) {
                $add('form control has no label', $control);
            }
        }

        foreach ($this->xpath->query('//button | //a[@href] | //summary | //*[@role="button"]') as $el) {
            if ($this->accessibleName($el) === '') {
                $add('has no accessible name', $el);
            }
        }

        foreach ($this->xpath->query('//svg[not(@aria-hidden="true")]') as $svg) {
            if ($this->insideHidden($svg)) {
                continue;
            }
            $hasName = $svg->getAttribute('aria-label') !== '' || $svg->hasAttribute('aria-labelledby') || $this->first('./title', $svg);
            // A drawing that holds links (the district map's pins) is a named group: an image can't contain links.
            $named = $hasName && ($svg->getAttribute('role') === 'img'
                || ($svg->getAttribute('role') === 'group' && $this->first('.//a[@href]', $svg)));
            if (! $named) {
                $add('<svg> is neither aria-hidden nor a named role="img" (or a named role="group" holding links)', $svg);
            }
        }

        // A box that scrolls sideways must be reachable and named, or keyboard users can't scroll it.
        foreach ($this->xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " scroll-region ") or contains(concat(" ", normalize-space(@class), " "), " overflow-x-auto ")]') as $box) {
            if ($box->getAttribute('tabindex') !== '0' || trim($box->getAttribute('aria-label')) === '') {
                $add('scrolling box needs tabindex="0", role="region" and an aria-label', $box);
            }
        }

        // A clickable card or row (.card-link) has exactly ONE control in total, and it is
        // the stretched link. A second link, button, field or form would sit under the
        // overlay and lose its clicks.
        $hasClass = fn (string $c) => 'contains(concat(" ", normalize-space(@class), " "), " '.$c.' ")';
        foreach ($this->xpath->query('//*['.$hasClass('card-link').']') as $card) {
            $controls = $this->xpath->query('.//a[@href] | .//button | .//input[not(@type="hidden")] | .//select | .//textarea | .//form | .//summary | .//*[@role="button" or @role="link"]', $card);
            $stretched = $this->xpath->query('.//a[@href]['.$hasClass('stretched-link').']', $card);
            if ($controls->length !== 1 || $stretched->length !== 1) {
                $add('.card-link must hold exactly one control, its stretched link (found '.$controls->length.' controls)', $card);
            }
        }
        foreach ($this->xpath->query('//a['.$hasClass('stretched-link').']') as $link) {
            if (! $this->xpath->query('ancestor::*['.$hasClass('card-link').']', $link)->length) {
                $add('.stretched-link outside a .card-link would cover the page', $link);
            }
        }

        foreach ($this->xpath->query('//table') as $table) {
            if (! $this->first('./caption', $table) && ! $table->hasAttribute('aria-label') && ! $table->hasAttribute('aria-labelledby')) {
                $add('<table> has no caption', $table);
            }
        }

        // Radios sharing a name are one question: it needs a group label.
        $radios = [];
        foreach ($this->xpath->query('//input[@type="radio"]') as $radio) {
            $radios[$radio->getAttribute('name')][] = $radio;
        }
        foreach ($radios as $group) {
            if (count($group) > 1 && ! $this->first('ancestor::fieldset[legend] | ancestor::*[@role="radiogroup"][@aria-label or @aria-labelledby]', $group[0])) {
                $add('radio group is not in a <fieldset> with a <legend>', $group[0]);
            }
        }

        // Every password input has its Show/Hide button (<x-password-input>): a real
        // button that controls it, named by its own visible text plus " password"
        // (no aria-label, no aria-pressed), and a polite status line in the same field.
        foreach ($this->xpath->query('//input[@type="password"]') as $input) {
            $id = $input->getAttribute('id');
            $toggle = $id === '' ? null : $this->first('//button[@data-password-toggle][@aria-controls="'.$id.'"]');
            if (! $toggle) {
                $add('password field has no Show/Hide button', $input);

                continue;
            }
            $visible = trim(preg_replace('/\s+/', ' ', $toggle->textContent));
            if ($toggle->getAttribute('type') !== 'button'
                || $toggle->hasAttribute('aria-pressed') || $toggle->hasAttribute('aria-label')
                || ! preg_match('/^(Show|Hide) password$/', $visible)) {
                $add('password toggle must be type="button", named by its visible text ("Show password" / "Hide password"), with no aria-label or aria-pressed', $toggle);
            }
            if (! $this->first('ancestor::*[@data-password-field]//*[@role="status"][@aria-live="polite"][@data-password-status]', $toggle)) {
                $add('password toggle has no polite status line', $toggle);
            }
        }

        // Every copy button (<x-copy-button>) copies something that is on the page, is
        // named by its visible text ("Copy …", no aria-label), and has a polite status
        // line to say "Copied." It never sits next to a secret (password, recovery or pay code).
        foreach ($this->xpath->query('//*[@data-copy]') as $button) {
            $target = ltrim($button->getAttribute('data-copy'), '#');
            if ($target === '' || ! $this->first('//*[@id="'.$target.'"]')) {
                $add('copy button points at an id that is not on the page', $button);
            }
            // The name is the text a screen reader reads: aria-hidden parts (icons, the
            // "Copy"/"Copied" tooltip) don't count, so a hidden "Copy x" span must be there.
            $name = '';
            foreach ($this->xpath->query('.//text()[not(ancestor::*[@aria-hidden="true"])]', $button) as $text) {
                $name .= $text->nodeValue;
            }
            $visible = trim(preg_replace('/\s+/', ' ', $name));
            if ($button->nodeName !== 'button' || $button->getAttribute('type') !== 'button'
                || $button->hasAttribute('aria-label') || ! str_starts_with($visible, 'Copy ')) {
                $add('copy button must be <button type="button"> named by its visible text ("Copy <what>", visually hidden is fine; aria-hidden icons and tooltips do not count), with no aria-label', $button);
            }
            $status = ltrim($button->getAttribute('data-copy-status'), '#');
            if ($status === '' || ! $this->first('//*[@id="'.$status.'"][@role="status"][@aria-live="polite"]')) {
                $add('copy button has no polite status line to announce "Copied."', $button);
            }
            if ($this->first('//*[@id="'.$target.'"][@type="password"] | //*[@id="'.$target.'"]/ancestor-or-self::*[@data-pay-code or @data-recovery-codes]')) {
                $add('copy button must never copy a password, recovery code or pay code', $button);
            }
        }

        // x-field writes "{id}-hint" and "{id}-error" next to control #{id}; the control must point at them.
        foreach ($this->xpath->query('//*[@id]') as $el) {
            if (! preg_match('/^(.+)-(hint|error)$/', $el->getAttribute('id'), $m)) {
                continue;
            }
            $control = $this->first('//*[@id="'.$m[1].'"][self::input or self::select or self::textarea]');
            if ($control && ! in_array($el->getAttribute('id'), preg_split('/\s+/', $control->getAttribute('aria-describedby')), true)) {
                $add("field does not point at its {$m[2]} \"{$el->getAttribute('id')}\"", $control);
            }
        }

        foreach ($this->xpath->query('//*[@aria-invalid="true"]') as $el) {
            if (! $el->hasAttribute('aria-describedby')) {
                $add('invalid field does not point at its error message', $el);

                continue;
            }

            // Every id it points at exists (checked above), and at least one is a message
            // that says what is wrong.
            $ids = preg_split('/\s+/', trim($el->getAttribute('aria-describedby')));
            $saysWhatIsWrong = false;
            foreach ($ids as $id) {
                if (preg_match('/-error$/', $id) || $id === 'adjudicate-error') {
                    $saysWhatIsWrong = true;
                }
            }
            if (! $saysWhatIsWrong) {
                $add('invalid field points only at hints, none at an error message', $el);
            }
        }

        // A form that shows an error says so at its top: "Please fix N things" with a
        // link to each field (<x-error-summary>), and every link lands on an element.
        $messageInForm = './/*[@id and substring(@id, string-length(@id) - 5) = "-error"]';
        foreach ($this->xpath->query('//form['.$messageInForm.'][not(.//*[@data-error-summary])]') as $form) {
            $add('form shows an error but has no error summary (<x-error-summary>)', $form);
        }
        foreach ($this->xpath->query('//*[@data-error-summary]') as $summary) {
            if ($summary->getAttribute('role') !== 'alert') {
                $add('error summary is not role="alert"', $summary);
            }
            foreach ($this->xpath->query('.//a[@href]', $summary) as $link) {
                $target = ltrim($link->getAttribute('href'), '#');
                if ($target === '' || ! $this->first('//*[@id="'.$target.'"]')) {
                    $add("error summary links to \"{$target}\", which is not on the page", $link);
                }
            }
        }

        foreach ($this->confirmDialogProblems() as [$message, $node]) {
            $add($message, $node);
        }

        return $problems;
    }

    /**
     * <x-confirm>: every button with data-confirm opens a dialog that exists, is
     * named and described, starts on "Keep it", and whose confirm button sends
     * that same form (with data-busy) with confirmed=<key>. Never inside a menu
     * panel, which hides everything in it when closed.
     *
     * @return list<array{string, ?DOMNode}>
     */
    private function confirmDialogProblems(): array
    {
        $problems = [];
        foreach ($this->xpath->query('//*[@data-confirm]') as $trigger) {
            $dialogId = $trigger->getAttribute('data-confirm');
            $dialog = $this->first('//dialog[@data-confirm-dialog][@id="'.$dialogId.'"]');
            if (! $dialog) {
                $problems[] = ["data-confirm points at no confirmation dialog \"{$dialogId}\"", $trigger];

                continue;
            }
            $form = $trigger->hasAttribute('form')
                ? $this->first('//form[@id="'.$trigger->getAttribute('form').'"]')
                : $this->first('ancestor::form', $trigger);
            if (! $form || $form->getAttribute('id') === '') {
                $problems[] = ['confirmation trigger is not in a form with an id', $trigger];

                continue;
            }
            if ($trigger->getAttribute('type') !== 'submit') {
                $problems[] = ['confirmation trigger must be a submit button (it is the no-JavaScript path)', $trigger];
            }
            if (! $form->hasAttribute('data-busy')) {
                $problems[] = ['confirmed form has no data-busy', $form];
            }
            if (! $dialog->hasAttribute('aria-labelledby') || ! $dialog->hasAttribute('aria-describedby')) {
                $problems[] = ['confirmation dialog needs aria-labelledby and aria-describedby', $dialog];
            }
            if ($this->first('ancestor::*[@data-menu-panel]', $dialog)) {
                $problems[] = ['confirmation dialog is inside a menu panel, which hides it', $dialog];
            }
            $keep = $this->first('.//button[@data-dialog-close]', $dialog);
            if (! $keep || $keep->getAttribute('type') !== 'button' || ! $keep->hasAttribute('autofocus') || trim($keep->textContent) !== 'Keep it') {
                $problems[] = ['confirmation dialog must start on a "Keep it" button (type="button", autofocus, data-dialog-close)', $dialog];
            }
            $confirm = $this->first('.//button[@type="submit"][@name="confirmed"]', $dialog);
            if (! $confirm || $confirm->getAttribute('value') === '' || $confirm->getAttribute('form') !== $form->getAttribute('id')) {
                $problems[] = ['confirmation dialog\'s button must send its form with confirmed=<key>', $dialog];
            } elseif ($trigger->hasAttribute('formaction') && $confirm->getAttribute('formaction') !== $trigger->getAttribute('formaction')) {
                $problems[] = ['confirmation dialog\'s button must post where its trigger does (formaction)', $dialog];
            }
        }

        return $problems;
    }

    private function controlHasLabel(DOMElement $control): bool
    {
        if (trim($control->getAttribute('aria-label')) !== '' || $control->hasAttribute('aria-labelledby')) {
            return true;
        }
        if ($this->first('ancestor::label', $control)) {
            return true;
        }
        $id = $control->getAttribute('id');

        return $id !== '' && $this->first('//label[@for="'.$id.'"]') !== null;
    }

    /** Text a screen reader would announce, skipping aria-hidden parts. */
    private function accessibleName(DOMElement $el): string
    {
        if (trim($el->getAttribute('aria-label')) !== '') {
            return trim($el->getAttribute('aria-label'));
        }
        if ($el->hasAttribute('aria-labelledby')) {
            return 'labelled';
        }

        return trim(preg_replace('/\s+/', ' ', $this->visibleText($el)));
    }

    private function visibleText(DOMNode $node): string
    {
        if ($node instanceof DOMElement) {
            if ($node->getAttribute('aria-hidden') === 'true') {
                return '';
            }
            if ($node->nodeName === 'img') {
                return $node->getAttribute('alt');
            }
            if ($node->nodeName === 'svg') {
                return $node->getAttribute('aria-label');
            }
        }
        if ($node->nodeType === XML_TEXT_NODE) {
            return $node->textContent;
        }

        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= ' '.$this->visibleText($child);
        }

        return $text;
    }

    private function insideHidden(DOMElement $el): bool
    {
        return $this->first('ancestor-or-self::*[@aria-hidden="true"]', $el) !== null;
    }

    private function first(string $query, ?DOMNode $context = null): ?DOMElement
    {
        $node = $this->xpath->query($query, $context)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function describe(DOMElement $el): string
    {
        $html = $this->doc->saveHTML($el);
        $open = substr($html, 0, (int) strpos($html, '>') + 1);

        return mb_strimwidth(preg_replace('/\s+/', ' ', $open), 0, 160, '…');
    }
}
