<?php

declare(strict_types=1);

namespace App\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function rank(): int
    {
        return match ($this) {
            self::Pending => 10,
            self::Failed => 80,
            self::Canceled => 80,
            self::Succeeded => 100,
        };
    }

    public function isTerminal(): bool
    {
        return $this !== self::Pending;
    }
}
