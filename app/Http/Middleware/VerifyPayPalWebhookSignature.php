<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Provider;
use App\Payments\Webhooks\PayPalSignatureVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyPayPalWebhookSignature
{
    public function __construct(private readonly PayPalSignatureVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ! $this->verifier->verify($request, $payload)) {
            Log::channel('payments')->warning('webhook.signature_rejected', [
                'provider' => Provider::PayPal->value,
                'ip' => $request->ip(),
                'transmission_id' => $request->header('paypal-transmission-id'),
            ]);

            return response()->json([
                'error' => 'invalid_signature',
                'message' => 'PayPal could not verify this transmission.',
            ], Response::HTTP_BAD_REQUEST);
        }

        return $next($request);
    }
}
