<?php

declare(strict_types=1);

namespace Tests\Feature\Panel;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Payments\Services\PaymentStateMachine;
use App\Sandbox\WebhookSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

class PanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The panel is behind a password now; these tests are about what it
        // does once you are through the door. The door itself is PanelAuthTest.
        config(['panel.password' => 'panel-test-secret']);
        $this->withSession([config('panel.session_key') => true]);
    }

    #[Test]
    public function the_dashboard_lists_orders(): void
    {
        $order = Order::factory()->currency('KZT', 4_785_000)->create();

        $this->get('/panel')
            ->assertSuccessful()
            ->assertSee($order->reference)
            ->assertSee('47850.00 KZT');
    }

    #[Test]
    public function it_creates_an_order_from_a_human_amount(): void
    {
        $this->post('/panel/orders', ['amount' => '19.99', 'currency' => 'USD'])
            ->assertRedirect();

        // Typed in as 19.99, stored as 1999 minor units. No float in between.
        $this->assertSame(1999, Order::firstOrFail()->amount_minor);
    }

    #[Test]
    public function paying_twice_from_the_panel_produces_one_payment(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        $order = Order::factory()->currency('USD', 10_000)->create();

        $this->post("/panel/orders/{$order->public_id}/pay", ['provider' => 'stripe'])->assertRedirect();
        $this->post("/panel/orders/{$order->public_id}/pay", ['provider' => 'stripe'])->assertRedirect();

        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    #[Test]
    public function the_chaos_dropdown_drives_the_ambiguous_path(): void
    {
        (new FakeStripeApi)->bind();
        $order = Order::factory()->currency('USD', 10_000)->create();

        $this->post("/panel/orders/{$order->public_id}/pay", [
            'provider' => 'stripe',
            'chaos' => 'lost_response',
        ])->assertRedirect();

        $payment = Payment::firstOrFail();
        $this->assertSame(PaymentStatus::Unknown, $payment->status);
        $this->assertNotNull($payment->ambiguous_at);
    }

    #[Test]
    public function an_over_refund_is_reported_rather_than_thrown(): void
    {
        (new FakeStripeApi)->bind();
        $order = Order::factory()->currency('USD', 10_000)->create();
        $payment = Payment::factory()->forOrder($order)->succeeded()->create();
        app(PaymentStateMachine::class)->syncOrder($order);

        $this->post("/panel/payments/{$payment->public_id}/refund", ['amount' => '500.00'])
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    #[Test]
    public function the_simulated_webhook_is_a_payload_our_own_endpoint_accepts(): void
    {
        $order = Order::factory()->currency('USD', 10_000)->create();
        $payment = Payment::factory()->forOrder($order)->create([
            'provider_payment_id' => 'pi_panel_0001',
            'provider_capture_id' => 'ch_panel_0001',
        ]);

        // Capture the loop-back call the simulator makes instead of letting it
        // hit the network...
        Http::fake(['*' => Http::response(['received' => true])]);

        app(WebhookSimulator::class)->deliver($payment, 'payment_intent.succeeded');

        $sent = null;
        Http::assertSent(function (ClientRequest $request) use (&$sent) {
            $sent = $request;

            return str_contains($request->url(), '/webhooks/stripe');
        });

        $this->assertNotNull($sent);

        // ...then feed exactly those bytes and headers into the real endpoint.
        // If the generated signature or shape were wrong, this would 400.
        $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'HTTP_STRIPE_SIGNATURE' => $sent->header('Stripe-Signature')[0],
                'CONTENT_TYPE' => 'application/json',
            ],
            content: $sent->body(),
        )->assertSuccessful();

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
    }

    #[Test]
    public function a_deliberately_broken_signature_is_rejected_by_our_own_endpoint(): void
    {
        $order = Order::factory()->currency('USD', 10_000)->create();
        $payment = Payment::factory()->forOrder($order)->create();

        Http::fake(['*' => Http::response(['received' => true])]);

        app(WebhookSimulator::class)->deliver($payment, 'payment_intent.succeeded', breakSignature: true);

        $sent = null;
        Http::assertSent(function (ClientRequest $request) use (&$sent) {
            $sent = $request;

            return true;
        });

        $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'HTTP_STRIPE_SIGNATURE' => $sent->header('Stripe-Signature')[0],
                'CONTENT_TYPE' => 'application/json',
            ],
            content: $sent->body(),
        )->assertStatus(400);

        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_redelivery_reuses_the_event_id_so_the_dedupe_index_can_do_its_job(): void
    {
        $order = Order::factory()->currency('USD', 10_000)->create();
        $payment = Payment::factory()->forOrder($order)->create([
            'provider_payment_id' => 'pi_panel_0002',
        ]);

        Http::fake(['*' => Http::response(['received' => true])]);

        $first = app(WebhookSimulator::class)->deliver($payment, 'payment_intent.succeeded');
        $second = app(WebhookSimulator::class)->deliver($payment, 'payment_intent.succeeded', redeliver: true);
        $third = app(WebhookSimulator::class)->deliver($payment, 'payment_intent.succeeded');

        $this->assertSame($first['event_id'], $second['event_id'], 'a redelivery must carry the original id');
        $this->assertNotSame($first['event_id'], $third['event_id'], 'a fresh send must not');
    }

    #[Test]
    public function the_reset_button_clears_the_sandbox(): void
    {
        config(['payments.simulator.enabled' => true]);

        $order = Order::factory()->currency('USD', 10_000)->create();
        Payment::factory()->forOrder($order)->succeeded()->create();

        $this->post('/panel/reset')->assertRedirect();

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Payment::count());
    }

    #[Test]
    public function reset_is_refused_when_the_simulator_is_off(): void
    {
        config(['payments.simulator.enabled' => false]);

        // Guard against someone pointing the panel at real credentials and then
        // clicking a button that wipes the ledger.
        $this->post('/panel/reset')->assertForbidden();
    }
}
