<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

class ReconcileCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_reports_nothing_when_both_ledgers_agree(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        $payment = $this->succeededPayment('ch_agree_0001');
        $stripe->balanceTransactions = [$this->balanceTransaction('ch_agree_0001', $payment->amount_minor)];

        $this->artisan('payments:reconcile', ['--provider' => 'stripe', '--days' => 1])
            ->expectsOutputToContain('No discrepancies')
            ->assertSuccessful();
    }

    #[Test]
    public function it_flags_money_the_provider_has_that_we_do_not(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        // A charge exists at Stripe with no local record — a customer paid for
        // something nobody is going to ship.
        $stripe->balanceTransactions = [$this->balanceTransaction('ch_orphan_0001', 4_200)];

        $this->artisan('payments:reconcile', ['--provider' => 'stripe', '--days' => 1])
            ->assertFailed();

        $this->assertDatabaseHas('payment_audit_logs', ['action' => 'reconciliation.discrepancy']);
        $this->assertStringContainsString(
            'missing_locally',
            (string) json_encode(PaymentAuditLog::where('action', 'reconciliation.discrepancy')->first()?->context),
        );
    }

    #[Test]
    public function it_flags_a_local_success_the_provider_never_recorded(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        $this->succeededPayment('ch_phantom_0001');
        $stripe->balanceTransactions = [];

        $this->artisan('payments:reconcile', ['--provider' => 'stripe', '--days' => 1])->assertFailed();

        $kinds = PaymentAuditLog::where('action', 'reconciliation.discrepancy')
            ->get()
            ->pluck('context.kind')
            ->all();

        $this->assertContains('missing_at_provider', $kinds);
    }

    #[Test]
    public function it_keeps_surfacing_payments_whose_outcome_is_still_unknown(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        $stripe->balanceTransactions = [];

        $order = Order::factory()->currency('USD', 10_000)->create();
        Payment::factory()->forOrder($order)->create([
            'status' => PaymentStatus::Unknown,
            'ambiguous_at' => now()->subHours(3),
            'probe_attempts' => 5,
        ]);

        $this->artisan('payments:reconcile', ['--provider' => 'stripe', '--days' => 1])->assertFailed();

        $kinds = PaymentAuditLog::where('action', 'reconciliation.discrepancy')
            ->get()
            ->pluck('context.kind')
            ->all();

        // An unresolved outcome must not quietly disappear from the report just
        // because nobody has looked at it yet.
        $this->assertContains('unresolved_outcome', $kinds);
    }

    private function succeededPayment(string $chargeId): Payment
    {
        $order = Order::factory()->currency('USD', 10_000)->create();

        return Payment::factory()->forOrder($order)->succeeded()->create([
            'provider_capture_id' => $chargeId,
        ]);
    }

    /** @return array<string, mixed> */
    private function balanceTransaction(string $sourceId, int $amount): array
    {
        return [
            'id' => 'txn_'.substr(md5($sourceId), 0, 16),
            'object' => 'balance_transaction',
            'amount' => $amount,
            'currency' => 'usd',
            'created' => now()->timestamp,
            'source' => $sourceId,
            'status' => 'available',
            'type' => 'charge',
        ];
    }
}
