<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Models\WebhookEvent;
use App\Payments\Webhooks\StripeSignatureVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SendsWebhooks;
use Tests\TestCase;

class StripeSignatureTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function an_unsigned_request_is_rejected_before_anything_is_stored(): void
    {
        $response = $this->postJson('/webhooks/stripe', $this->stripeFixture('payment_intent.succeeded'));

        $response->assertStatus(400)->assertJsonPath('error', 'invalid_signature');
        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_signature_made_with_the_wrong_secret_is_rejected(): void
    {
        $response = $this->postStripeWebhook(
            $this->stripeFixture('payment_intent.succeeded'),
            secret: 'whsec_someone_elses_secret',
        );

        $response->assertStatus(400);
        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_replayed_old_signature_is_rejected(): void
    {
        // Correctly signed, but captured an hour ago — the timestamp check is
        // what stops a recorded request being replayed at us forever.
        $response = $this->postStripeWebhook(
            $this->stripeFixture('payment_intent.succeeded'),
            timestamp: now()->subHour()->timestamp,
        );

        $response->assertStatus(400);
        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_tampered_body_no_longer_matches_its_signature(): void
    {
        $event = $this->stripeFixture('payment_intent.succeeded');
        $body = (string) json_encode($event);
        $signature = app(StripeSignatureVerifier::class)
            ->sign($body, (string) config('services.stripe.webhook_secret'));

        // Same signature, different amount.
        $tampered = $this->stripeFixture('payment_intent.succeeded', ['data.object.amount' => 1]);

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode($tampered),
        );

        $response->assertStatus(400);
        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_correctly_signed_event_is_accepted_and_stored(): void
    {
        $response = $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded'));

        $response->assertSuccessful()->assertJsonPath('received', true);

        $event = WebhookEvent::firstOrFail();
        $this->assertTrue($event->signature_verified);
        $this->assertSame('evt_3PsandboxSucceeded01', $event->provider_event_id);
        // Ordering is based on Stripe's clock, not ours.
        $this->assertSame(1735689600, $event->occurred_at?->timestamp);
    }
}
