<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAuditLog;
use App\Payments\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\FakeStripeApi;
use Tests\Support\SendsWebhooks;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function audit_rows_cannot_be_edited(): void
    {
        (new FakeStripeApi)->bind();
        app(PaymentService::class)->pay(Order::factory()->currency('USD', 10_000)->create());

        $entry = PaymentAuditLog::firstOrFail();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('append-only');

        $entry->update(['to_status' => 'something_else']);
    }

    #[Test]
    public function audit_rows_cannot_be_deleted(): void
    {
        (new FakeStripeApi)->bind();
        app(PaymentService::class)->pay(Order::factory()->currency('USD', 10_000)->create());

        $this->expectException(RuntimeException::class);

        PaymentAuditLog::firstOrFail()->delete();
    }

    #[Test]
    public function a_charge_leaves_a_readable_trail(): void
    {
        (new FakeStripeApi)->bind();
        $order = Order::factory()->currency('USD', 10_000)->create();

        $payment = app(PaymentService::class)->pay($order);

        $actions = PaymentAuditLog::where('order_id', $order->id)->pluck('action')->all();

        $this->assertContains('payment.created', $actions);
        $this->assertContains('payment.status_changed', $actions);
        $this->assertContains('order.status_changed', $actions);

        $created = PaymentAuditLog::where('action', 'payment.created')->firstOrFail();
        $this->assertSame($payment->id, $created->payment_id);
        $this->assertSame($payment->idempotency_key, $created->context['idempotency_key']);
        $this->assertSame(10_000, $created->amount_minor);
        $this->assertSame('USD', $created->currency_code);
    }

    #[Test]
    public function every_row_from_one_request_shares_a_correlation_id(): void
    {
        (new FakeStripeApi)->bind();
        $order = Order::factory()->currency('USD', 10_000)->create();

        $this->withHeaders(['X-Correlation-Id' => 'trace-abc-123'])
            ->postJson("/api/orders/{$order->public_id}/pay")
            ->assertSuccessful();

        $ids = PaymentAuditLog::pluck('correlation_id')->unique()->all();

        $this->assertSame(['trace-abc-123'], array_values($ids));
    }

    #[Test]
    public function a_webhook_links_its_audit_rows_back_to_the_event(): void
    {
        $order = Order::factory()->currency('USD', 10_000)->create();
        Payment::factory()->forOrder($order)->create([
            'provider_payment_id' => 'pi_3PsandboxSucceeded01',
        ]);

        $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded'));

        $entry = PaymentAuditLog::where('action', 'payment.status_changed')->firstOrFail();

        $this->assertNotNull($entry->webhook_event_id);
        $this->assertSame('webhook:stripe', $entry->actor);
    }
}
