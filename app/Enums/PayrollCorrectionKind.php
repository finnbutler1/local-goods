<?php

namespace App\Enums;

/** What HR can tell payroll after a gift (ADR 0065). Fixed choices, never typed text. */
enum PayrollCorrectionKind: string
{
    case CoverChanged = 'cover_changed';
    case GivenByMistake = 'given_by_mistake';
    case Repaid = 'repaid';

    /** Takes back one of the others. Never cancelled itself. */
    case Cancelled = 'cancelled';

    /** @return list<self> what HR can record; a cancellation has its own button */
    public static function recordable(): array
    {
        return [self::CoverChanged, self::GivenByMistake, self::Repaid];
    }

    public function label(): string
    {
        return match ($this) {
            self::CoverChanged => 'Who covers the tax changed',
            self::GivenByMistake => 'Given by mistake',
            self::Repaid => 'Repaid outside Local Goods',
            self::Cancelled => 'Correction cancelled',
        };
    }
}
