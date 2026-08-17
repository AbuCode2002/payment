<?php

declare(strict_types=1);

namespace App\Payments\Webhooks;

use App\Enums\Provider;
use App\Payments\Exceptions\ProviderException;
use App\Payments\Providers\PayPalProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * PayPal does not sign with a shared secret — it signs with a certificate and
 * expects you to call its verification endpoint (or reimplement the cert chain
 * check yourself). We call the endpoint.
 *
 * The `cert_url` is attacker-controlled input, so it is checked against a
 * paypal.com allowlist before it is ever forwarded: blindly passing it on is a
 * textbook SSRF.
 */
class PayPalSignatureVerifier
{
    private const REQUIRED_HEADERS = [
        'paypal-auth-algo',
        'paypal-cert-url',
        'paypal-transmission-id',
        'paypal-transmission-sig',
        'paypal-transmission-time',
    ];

    public function __construct(private readonly PayPalProvider $provider) {}

    /** @param array<string, mixed> $payload */
    public function verify(Request $request, array $payload): bool
    {
        foreach (self::REQUIRED_HEADERS as $header) {
            if (! $request->hasHeader($header)) {
                return false;
            }
        }

        $certUrl = (string) $request->header('paypal-cert-url');

        if (! $this->isTrustedCertUrl($certUrl)) {
            Log::channel('payments')->warning('webhook.paypal.untrusted_cert_url', [
                'provider' => Provider::PayPal->value,
                'cert_url' => $certUrl,
            ]);

            return false;
        }

        $webhookId = (string) config('services.paypal.webhook_id');

        if ($webhookId === '') {
            return false;
        }

        try {
            $response = Http::withToken($this->provider->publicAccessToken())
                ->timeout((int) config('payments.http.timeout', 8))
                ->post(
                    rtrim((string) config('services.paypal.base_url'), '/').'/v1/notifications/verify-webhook-signature',
                    [
                        'auth_algo' => $request->header('paypal-auth-algo'),
                        'cert_url' => $certUrl,
                        'transmission_id' => $request->header('paypal-transmission-id'),
                        'transmission_sig' => $request->header('paypal-transmission-sig'),
                        'transmission_time' => $request->header('paypal-transmission-time'),
                        'webhook_id' => $webhookId,
                        'webhook_event' => $payload,
                    ],
                );
        } catch (ProviderException|ConnectionException $e) {
            // Cannot verify => cannot trust. Rejecting means PayPal redelivers,
            // which is exactly the behaviour we want; accepting unverified
            // events "to be safe" would be the opposite of safe.
            Log::channel('payments')->error('webhook.paypal.verification_unavailable', [
                'provider' => Provider::PayPal->value,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return $response->successful()
            && strtoupper((string) (((array) $response->json())['verification_status'] ?? '')) === 'SUCCESS';
    }

    private function isTrustedCertUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! is_string($host) || $scheme !== 'https') {
            return false;
        }

        return $host === 'paypal.com'
            || str_ends_with($host, '.paypal.com');
    }
}
