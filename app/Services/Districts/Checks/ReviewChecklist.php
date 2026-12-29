<?php

namespace App\Services\Districts\Checks;

use App\Models\MerchantApplication;
use App\Models\MerchantApplicationCheck;
use InvalidArgumentException;

/**
 * What the reviewer confirmed before deciding (ADR 0058): four things looked
 * at, and for each open line why it is accepted. It is tied to the exact
 * answers and results that were on the page: if either changed meanwhile, the
 * decision is refused. Saved with the decision.
 */
final readonly class ReviewChecklist
{
    public const TICKS = [
        'licence' => 'I looked at the license result.',
        'independence' => 'I read the independence answers and compared them with what I know about this shop.',
        'duplicates' => 'I looked at the duplicates result.',
        'open' => 'I looked into whether the shop is really open: I visited it, called it, or know it.',
    ];

    public const TICK_ALL = 'Tick each line once you have looked at it.';

    public const EXPLAIN = 'Say why you approve with this line open (at least 5 characters).';

    public const NOT_SIGNED = 'The shop hasn\'t signed for its answers yet, so it can\'t be approved. It can finish from its private status link.';

    public const NOT_INDEPENDENT = 'These answers don\'t meet the independence rule, so this shop can\'t be approved. If an answer is wrong, ask the shop to correct it.';

    /**
     * @param  list<string>  $ticks
     * @param  array<string, string>  $explanations  check name => why it is accepted
     */
    public function __construct(public string $seen, public array $ticks, public array $explanations = []) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'seen' => ['required', 'string', 'max:40'],
            'ticks' => ['nullable', 'array:'.implode(',', array_keys(self::TICKS))],
            ...array_fill_keys(array_map(fn ($t) => 'ticks.'.$t, array_keys(self::TICKS)), ['accepted']),
            'explanations' => ['nullable', 'array:'.implode(',', array_keys(ApplicationChecks::LINES))],
            'explanations.*' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['seen.*' => 'Reload the page and look at the checks again.', 'ticks.*' => self::TICK_ALL, 'explanations.*.max' => 'Keep it under 500 characters.'];
    }

    /** @param  array<string, mixed>  $data  checked with rules() */
    public static function from(array $data): self
    {
        return new self($data['seen'], array_keys($data['ticks']), array_filter(array_map(fn ($t) => trim((string) $t), $data['explanations'] ?? [])));
    }

    /** Which answers and results a page showed. The email line is left out: the shop confirming its address can only help. */
    public static function key(MerchantApplication $application): string
    {
        $checks = MerchantApplicationCheck::where('merchant_application_id', $application->id)->where('name', '!=', 'email')->max('id');

        return ($application->statement()?->id ?? 0).'.'.($checks ?? 0);
    }

    /** Why this application can't be approved, whatever anyone writes, or null. */
    public static function blocked(MerchantApplication $application): ?string
    {
        $lines = ApplicationChecks::newest($application);

        return match (true) {
            ! $application->is_sample && $application->statement() === null => self::NOT_SIGNED,
            ($lines['independence']->result ?? null) === ApplicationChecks::FAILED => self::NOT_INDEPENDENT,
            default => null,
        };
    }

    /** @return list<string> the open lines with no explanation */
    public function unexplained(MerchantApplication $application): array
    {
        return array_keys(array_filter(ApplicationChecks::newest($application),
            fn (MerchantApplicationCheck $line, string $name) => $line->needsExplanation() && mb_strlen($this->explanations[$name] ?? '') < 5, ARRAY_FILTER_USE_BOTH));
    }

    /** Refuses a decision on anything but what was on the page, or without every tick. Inside the decision's transaction, with the row locked. */
    public function ensureFor(MerchantApplication $application, string $movedOn): void
    {
        if (! hash_equals(self::key($application), $this->seen)) {
            throw new InvalidArgumentException($movedOn);
        }
        if (array_diff(array_keys(self::TICKS), $this->ticks) !== []) {
            throw new InvalidArgumentException(self::TICK_ALL);
        }
    }

    /** @return array<string, mixed> saved with the decision */
    public function toSave(MerchantApplication $application): array
    {
        $lines = ApplicationChecks::newest($application);

        return [
            'statement_id' => $application->statement()?->id,
            'ticks' => array_values(array_intersect(array_keys(self::TICKS), $this->ticks)),
            'results' => array_map(fn (MerchantApplicationCheck $l) => ['result' => $l->result, 'reason' => $l->reason, 'checked_at' => $l->checked_at?->toIso8601String()], $lines),
            // Only for lines that were open: nothing else typed is kept.
            'explanations' => array_intersect_key($this->explanations, array_filter($lines, fn ($l) => $l->needsExplanation())),
        ];
    }
}
