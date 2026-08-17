<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Provider;
use App\Payments\Webhooks\StripeSignatureVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects unsigned or badly signed Stripe webhooks with 400 *before* the
 * controller runs — nothing is parsed, stored or queued until the signature
 * checks out.
 */
class VerifyStripeWebhookSignature
{
    public function __construct(private readonly StripeSignatureVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        // getContent() gives the untouched body. Anything re-encoded would hash
        // differently and fail verification for the wrong reason.
        $verified = $this->verifier->verify(
            $request->getContent(),
            $request->header('Stripe-Signature'),
        );

        if (! $verified) {
            Log::channel('payments')->warning('webhook.signature_rejected', [
                'provider' => Provider::Stripe->value,
                'ip' => $request->ip(),
                'has_signature_header' => $request->hasHeader('Stripe-Signature'),
                'body_bytes' => strlen($request->getContent()),
            ]);

            return response()->json([
                'error' => 'invalid_signature',
                'message' => 'The Stripe-Signature header is missing, malformed, stale or does not match the payload.',
            ], Response::HTTP_BAD_REQUEST);
        }

        return $next($request);
    }
}
