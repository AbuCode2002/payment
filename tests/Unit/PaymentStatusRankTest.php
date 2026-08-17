<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\PaymentStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentStatusRankTest extends TestCase
{
    #[Test]
    public function success_outranks_every_earlier_state(): void
    {
        foreach ([PaymentStatus::Pending, PaymentStatus::Processing, PaymentStatus::RequiresAction] as $earlier) {
            $this->assertGreaterThan(
                $earlier->rank(),
                PaymentStatus::Succeeded->rank(),
                "succeeded must outrank {$earlier->value}",
            );
        }
    }

    #[Test]
    public function a_retried_intent_may_still_succeed_after_failing(): void
    {
        // Stripe lets a customer retry the same PaymentIntent, so this ordering
        // has to be allowed rather than treated as corruption.
        $this->assertGreaterThan(PaymentStatus::Failed->rank(), PaymentStatus::Succeeded->rank());
    }

    #[Test]
    public function unknown_never_overwrites_anything_the_provider_told_us(): void
    {
        foreach (PaymentStatus::cases() as $status) {
            if ($status === PaymentStatus::Unknown) {
                continue;
            }

            $this->assertLessThan($status->rank(), PaymentStatus::Unknown->rank());
        }
    }

    #[Test]
    public function ambiguous_payments_still_count_as_in_flight(): void
    {
        // This is what stops a second charge while the outcome is unresolved.
        $this->assertTrue(PaymentStatus::Unknown->isInFlight());
        $this->assertFalse(PaymentStatus::Unknown->isTerminal());
    }
}
