<?php

namespace Tests\Concerns;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;

/**
 * Sends the form that is really on the page (ADR 0052): its hidden fields,
 * one-time key included, are read from the HTML and never made up here, so a
 * form that is missing its key fails. Turns the shared helper off.
 */
trait SubmitsRealForms
{
    protected function setUpSubmitsRealForms(): void
    {
        $this->addFormKeys = false;
    }

    /**
     * The hidden fields of the page's form that posts to $action (and has these hidden values), without the CSRF token.
     *
     * @param  array<string, string>  $having
     * @return array<string, string>
     */
    protected function formOn(string $page, string $action, array $having = []): array
    {
        $html = $this->get($page)->assertOk()->getContent();

        return self::formIn($html, $action, $having) ?? $this->fail("No form on {$page} posts to {$action}");
    }

    /**
     * @param  array<string, string>  $having
     * @return array<string, string>|null
     */
    protected static function formIn(string $html, string $action, array $having = []): ?array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//form[@method="POST"]') as $form) {
            /** @var DOMElement $form */
            if ($form->getAttribute('action') !== $action) {
                continue;
            }
            $fields = [];
            foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            unset($fields['_token']);
            if (array_intersect_assoc($having, $fields) === $having) {
                return $fields;
            }
        }

        return null;
    }

    /** What the person sees after a post: the message on the page they land on. */
    protected function messageAfter(TestResponse $response): string
    {
        foreach (['status', 'notice', 'error'] as $key) {
            if (is_string($message = $response->getSession()->get($key))) {
                return "{$key}: {$message}";
            }
        }

        return 'none';
    }
}
