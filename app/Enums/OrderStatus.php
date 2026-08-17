<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatus: string
{
    case Draft = 'draft';
    case AwaitingPayment = 'awaiting_payment';
    case Paid = 'paid';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    /**
     * A chargeback is open. The money is with us today and may not be tomorrow,
     * so this is emphatically NOT "paid" — fulfilment must stop looking at it.
     */
    case Disputed = 'disputed';
    case ChargebackLost = 'chargeback_lost';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function rank(): int
    {
        return match ($this) {
            self::Draft => 0,
            self::AwaitingPayment => 10,
            self::Failed => 40,
            self::Canceled => 45,
            self::Paid => 50,
            self::PartiallyRefunded => 60,
            self::Refunded => 70,
            // Disputes outrank every settlement state: once a dispute is open
            // the order stays visibly disputed until it resolves.
            self::Disputed => 80,
            self::ChargebackLost => 90,
        };
    }

    public function isPaidLike(): bool
    {
        return in_array($this, [self::Paid, self::PartiallyRefunded], true);
    }
}
