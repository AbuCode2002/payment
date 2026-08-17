<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Payment lifecycle.
 *
 * The `rank()` is the backbone of out-of-order webhook handling: providers do
 * not guarantee delivery order, so we never "apply the latest event we saw".
 * We only ever move a payment *forward* in rank, and for equal ranks the event
 * with the newer provider-side timestamp wins.
 */
enum PaymentStatus: string
{
    /** We asked, the answer never arrived. Neither success nor failure. */
    case Unknown = 'unknown';

    case Pending = 'pending';
    case Processing = 'processing';
    case RequiresAction = 'requires_action';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Succeeded = 'succeeded';

    public function rank(): int
    {
        return match ($this) {
            // Deliberately the lowest: an ambiguous local state must never
            // overwrite anything the provider actually told us.
            self::Unknown => 0,
            self::Pending => 10,
            self::Processing => 20,
            self::RequiresAction => 30,
            // Both terminal-negative. A later `succeeded` still wins, because a
            // PaymentIntent can be retried by the customer and go through.
            self::Failed => 80,
            self::Canceled => 80,
            self::Succeeded => 100,
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Canceled], true);
    }

    public function isSuccessful(): bool
    {
        return $this === self::Succeeded;
    }

    /** In flight: money may or may not move, do not start a second charge. */
    public function isInFlight(): bool
    {
        return in_array(
            $this,
            [self::Pending, self::Processing, self::RequiresAction, self::Unknown],
            true
        );
    }
}
