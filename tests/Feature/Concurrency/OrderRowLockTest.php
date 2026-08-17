<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Services\IdempotencyKeys;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * Race-condition defences, demonstrated rather than asserted by comment.
 *
 * The row-lock tests need a database with real row locks and two genuinely
 * separate sessions, so they open their own connections (outside the test
 * transaction) and are skipped on sqlite. Run them with `make test-concurrency`.
 *
 * The unique-index test runs everywhere, because that constraint is the
 * guarantee that still holds when the lock does not — a different database, a
 * misconfigured replica, a code path that forgot to lock.
 */
#[Group('concurrency')]
class OrderRowLockTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_second_worker_blocks_while_the_first_holds_the_order(): void
    {
        $this->skipUnlessRowLocksAreReal();

        [$a, $b] = [$this->probeConnection('a'), $this->probeConnection('b')];
        $orderId = $this->insertCommittedOrder($a);

        try {
            $a->beginTransaction();
            $a->table('orders')->where('id', $orderId)->lockForUpdate()->first();

            $b->statement('SET SESSION innodb_lock_wait_timeout = 1');

            $blocked = false;

            try {
                $b->table('orders')->where('id', $orderId)->lockForUpdate()->first();
            } catch (Throwable $e) {
                $blocked = str_contains(strtolower($e->getMessage()), 'lock wait timeout');
            }

            $this->assertTrue(
                $blocked,
                'Two webhooks for one order must serialise on the order row instead of interleaving.',
            );
        } finally {
            $a->rollBack();
            $a->table('orders')->where('id', $orderId)->delete();
        }
    }

    #[Test]
    public function the_lock_is_released_as_soon_as_the_transaction_commits(): void
    {
        $this->skipUnlessRowLocksAreReal();

        [$a, $b] = [$this->probeConnection('a'), $this->probeConnection('b')];
        $orderId = $this->insertCommittedOrder($a);

        try {
            $a->transaction(function () use ($a, $orderId): void {
                $a->table('orders')->where('id', $orderId)->lockForUpdate()->first();
            });

            $b->statement('SET SESSION innodb_lock_wait_timeout = 1');

            // No timeout: the provider HTTP call deliberately happens outside
            // the transaction, so this window stays measured in milliseconds.
            $this->assertNotNull($b->table('orders')->where('id', $orderId)->lockForUpdate()->first());
        } finally {
            $a->table('orders')->where('id', $orderId)->delete();
        }
    }

    #[Test]
    public function the_database_refuses_a_second_payment_for_the_same_idempotency_key(): void
    {
        $order = Order::factory()->currency('USD', 10_000)->create();

        $attributes = [
            'order_id' => $order->id,
            'provider' => Provider::Stripe,
            'idempotency_key' => IdempotencyKeys::forCharge($order->public_id, 1),
            'attempt' => 1,
            'status' => PaymentStatus::Pending,
            'currency_code' => 'USD',
            'amount_minor' => 10_000,
        ];

        Payment::create($attributes);

        // The backstop under the row lock: even if two processes both decided
        // to insert, only one row can exist.
        $this->expectException(UniqueConstraintViolationException::class);

        Payment::create(array_merge($attributes, ['attempt' => 2]));
    }

    /** A connection outside the test transaction, so both sessions see committed data. */
    private function probeConnection(string $suffix): Connection
    {
        $default = DB::getDefaultConnection();
        $name = "lock_probe_{$suffix}";

        config(["database.connections.{$name}" => config("database.connections.{$default}")]);

        return DB::connection($name);
    }

    private function insertCommittedOrder(Connection $connection): int
    {
        return (int) $connection->table('orders')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'reference' => 'ORD-LOCK-'.strtoupper(Str::random(8)),
            'currency_code' => 'USD',
            'amount_minor' => 10_000,
            'base_currency_code' => 'USD',
            'base_amount_minor' => 10_000,
            'exchange_rate' => '1.0000000000',
            'exchange_rate_date' => now()->toDateString(),
            'status' => 'awaiting_payment',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function skipUnlessRowLocksAreReal(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row locking needs MySQL; run `make test-concurrency`.');
        }
    }
}
