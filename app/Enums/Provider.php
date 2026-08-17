<?php

declare(strict_types=1);

namespace App\Enums;

enum Provider: string
{
    case Stripe = 'stripe';
    case PayPal = 'paypal';

    public function label(): string
    {
        return match ($this) {
            self::Stripe => 'Stripe',
            self::PayPal => 'PayPal',
        };
    }
}
