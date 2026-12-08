<?php

namespace App\Support;

use LogicException;

/**
 * Used by <x-field>: wires the one control in its slot to the field's hint and
 * error. It sets aria-invalid and aria-describedby on that control and
 * touches nothing else (no other attribute, no text, no markup), and every
 * value it writes goes through e().
 *
 * It never guesses: with more than one control, a control whose id is not the
 * field's id, or a tag it cannot parse, it returns the slot unchanged and
 * throws a LogicException (outside production, so tests and page sweeps fail
 * loudly). In production it reports the problem and returns the slot unchanged.
 */
final class FieldControl
{
    private const CONTROL = '/<(input|select|textarea)(?=[\s\/>])/i';

    public static function apply(string $slot, string $id, bool $hasHint, ?string $error): string
    {
        try {
            return self::wire($slot, $id, $hasHint, $error);
        } catch (LogicException $e) {
            if (! app()->isProduction()) {
                throw $e;
            }
            report($e);

            return $slot;
        }
    }

    private static function wire(string $slot, string $id, bool $hasHint, ?string $error): string
    {
        $found = preg_match_all(self::CONTROL, $slot, $matches, PREG_OFFSET_CAPTURE);
        if ($found !== 1) {
            throw new LogicException("x-field \"{$id}\" needs exactly one input, select or textarea in its slot, found {$found}.");
        }

        $start = $matches[0][0][1];
        $nameEnd = $start + strlen($matches[0][0][0]);

        // Walk to the closing ">" of the opening tag, skipping quoted values.
        $length = strlen($slot);
        $quote = null;
        $end = null;
        for ($i = $nameEnd; $i < $length; $i++) {
            $char = $slot[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                // A quote only opens a value right after "=" (and spaces).
                $before = rtrim(substr($slot, $nameEnd, $i - $nameEnd));
                if (! str_ends_with($before, '=')) {
                    throw new LogicException("x-field \"{$id}\": the control's tag has a stray quote.");
                }
                $quote = $char;
            } elseif ($char === '>') {
                $end = $i;
                break;
            }
        }
        if ($end === null || $quote !== null) {
            throw new LogicException("x-field \"{$id}\": the control's tag is not closed.");
        }

        $attributes = substr($slot, $nameEnd, $end - $nameEnd);
        $selfClosing = str_ends_with(rtrim($attributes), '/');
        if ($selfClosing) {
            $attributes = substr(rtrim($attributes), 0, -1);
        }

        $parsed = self::parse($attributes, $id);
        if (($parsed['id'] ?? null) !== $id) {
            throw new LogicException("x-field \"{$id}\": the control's id is not \"{$id}\", so the label and hint would not point at it.");
        }

        $existing = $parsed['describedby'] ?? [];
        $tokens = array_values(array_filter($existing, fn (string $t) => ! in_array($t, ["{$id}-hint", "{$id}-error"], true)));
        if ($hasHint) {
            $tokens[] = "{$id}-hint";
        }
        if ($error) {
            $tokens[] = "{$id}-error";
        }
        $tokens = array_values(array_unique($tokens));

        // Rebuild: drop the two attributes, keep every other byte as it was.
        $kept = $attributes;
        foreach (array_reverse($parsed['ranges']) as [$from, $to]) {
            $kept = substr($kept, 0, $from).substr($kept, $to);
        }
        $kept = rtrim($kept);

        $added = '';
        if ($error) {
            $added .= ' aria-invalid="true"';
        }
        if ($tokens !== []) {
            $added .= ' aria-describedby="'.e(implode(' ', $tokens)).'"';
        }

        if ($parsed['ranges'] === [] && $added === '') {
            return $slot;
        }

        return substr($slot, 0, $nameEnd).$kept.$added.($selfClosing ? ' /' : '').substr($slot, $end);
    }

    /**
     * Reads the attribute text of one tag. Returns the control's id, its
     * aria-describedby ids and the byte ranges (with the whitespace before them)
     * of aria-invalid and aria-describedby, to be cut out.
     *
     * @return array{id?: string, describedby?: list<string>, ranges: list<array{int, int}>}
     */
    private static function parse(string $text, string $id): array
    {
        $result = ['ranges' => []];
        $position = 0;
        $length = strlen($text);

        while ($position < $length) {
            if (! preg_match('/\G(\s*)([^\s="\'>\/]+)(?:(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/', $text, $m, PREG_OFFSET_CAPTURE, $position)) {
                if (trim(substr($text, $position)) === '') {
                    break;
                }
                throw new LogicException("x-field \"{$id}\": could not read the control's attributes.");
            }

            $name = strtolower($m[2][0]);
            $raw = isset($m[4]) ? $m[4][0] : null;
            $value = $raw === null ? null : trim($raw, '"\'');
            $from = $m[0][1];
            $to = $from + strlen($m[0][0]);

            if ($name === 'id' && $value !== null) {
                $result['id'] = html_entity_decode($value);
            } elseif ($name === 'aria-describedby') {
                $result['describedby'] = array_values(array_filter(preg_split('/\s+/', html_entity_decode((string) $value))));
                $result['ranges'][] = [$from, $to];
            } elseif ($name === 'aria-invalid') {
                $result['ranges'][] = [$from, $to];
            }

            $position = $to;
        }

        return $result;
    }
}
