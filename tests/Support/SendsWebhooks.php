<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Payments\Webhooks\StripeSignatureVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

trait SendsWebhooks
{
    /**
     * @param  array<string, mixed>  $overrides  dot-notation patches applied to the fixture
     * @return array<string, mixed>
     */
    protected function stripeFixture(string $name, array $overrides = []): array
    {
        return $this->fixture("stripe/{$name}", $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function paypalFixture(string $name, array $overrides = []): array
    {
        return $this->fixture("paypal/{$name}", $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function fixture(string $path, array $overrides): array
    {
        $payload = (array) json_decode(
            (string) file_get_contents(__DIR__.'/../Fixtures/'.$path.'.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ($overrides as $key => $value) {
            data_set($payload, $key, $value);
        }

        return $payload;
    }

    /** @param array<string, mixed> $event */
    protected function postStripeWebhook(array $event, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $body = (string) json_encode($event);
        $signature = app(StripeSignatureVerifier::class)->sign(
            $body,
            $secret ?? (string) config('services.stripe.webhook_secret'),
            $timestamp,
        );

        return $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'HTTP_STRIPE_SIGNATURE' => $signature,
                'CONTENT_TYPE' => 'application/json',
            ],
            content: $body,
        );
    }

    /** @param array<string, mixed> $event */
    protected function postPayPalWebhook(array $event, bool $verified = true): TestResponse
    {
        $this->fakePayPalVerification($verified);

        return $this->call(
            method: 'POST',
            uri: '/webhooks/paypal',
            server: [
                'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA',
                'HTTP_PAYPAL_CERT_URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-abc',
                'HTTP_PAYPAL_TRANSMISSION_ID' => 'transmission-'.substr(md5((string) json_encode($event)), 0, 12),
                'HTTP_PAYPAL_TRANSMISSION_SIG' => 'signature-placeholder',
                'HTTP_PAYPAL_TRANSMISSION_TIME' => now()->toIso8601ZuluString(),
                'CONTENT_TYPE' => 'application/json',
            ],
            content: (string) json_encode($event),
        );
    }

    protected function fakePayPalVerification(bool $verified = true): void
    {
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'test-token', 'expires_in' => 32400]),
            '*/v1/notifications/verify-webhook-signature' => Http::response([
                'verification_status' => $verified ? 'SUCCESS' : 'FAILURE',
            ]),
        ]);
    }
}
