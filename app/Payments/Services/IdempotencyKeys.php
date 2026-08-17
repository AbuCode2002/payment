<?php

declare(strict_types=1);

namespace App\Payments\Services;

use Ramsey\Uuid\Uuid;

/**
 * Deterministic idempotency keys.
 *
 * The key is derived, never random: the same (order, attempt) pair always
 * produces the same UUIDv5, in this process, in another worker, and after a
 * redeploy. That is what makes the guarantee hold across the double-click, the
 * retried job and the replayed request alike — a random key would give each
 * caller its own "safe" charge, which is precisely the bug we are preventing.
 */
final class IdempotencyKeys
{
    public static function forCharge(string $orderPublicId, int $attempt): string
    {
        return self::derive("charge:{$orderPublicId}:{$attempt}");
    }

    /**
     * @param  string  $discriminator  the refund's own public id, or a key the
     *                                 caller supplied so their retry of "refund
     *                                 500 of this payment" stays one refund
     */
    public static function forRefund(string $paymentPublicId, string $discriminator): string
    {
        return self::derive("refund:{$paymentPublicId}:{$discriminator}");
    }

    private static function derive(string $name): string
    {
        $namespace = (string) config('payments.idempotency_namespace');

        return Uuid::uuid5($namespace, $name)->toString();
    }
}
