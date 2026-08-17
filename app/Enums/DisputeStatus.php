<?php

declare(strict_types=1);

namespace App\Enums;

enum DisputeStatus: string
{
    case WarningNeedsResponse = 'warning_needs_response';
    case NeedsResponse = 'needs_response';
    case UnderReview = 'under_review';
    case Won = 'won';
    case Lost = 'lost';
    case Closed = 'closed';

    public function rank(): int
    {
        return match ($this) {
            self::WarningNeedsResponse => 10,
            self::NeedsResponse => 20,
            self::UnderReview => 30,
            self::Won => 100,
            self::Lost => 100,
            self::Closed => 100,
        };
    }

    public function isResolved(): bool
    {
        return in_array($this, [self::Won, self::Lost, self::Closed], true);
    }
}
