<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Enums\Provider;
use App\Payments\Webhooks\WebhookIngestor;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Signature verification already happened in middleware, so by the time this
 * runs the payload is trusted. All this does is persist and enqueue — every
 * millisecond spent here is a millisecond closer to Stripe's timeout and a
 * redelivery we would then have to deduplicate.
 */
class StripeWebhookController
{
    public function __construct(private readonly WebhookIngestor $ingestor) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = (array) $request->json()->all();

        $eventId = (string) ($payload['id'] ?? '');
        $eventType = (string) ($payload['type'] ?? '');

        if ($eventId === '' || $eventType === '') {
            return response()->json(['error' => 'malformed_event'], 400);
        }

        $event = $this->ingestor->ingest(
            provider: Provider::Stripe,
            payload: $payload,
            providerEventId: $eventId,
            eventType: $eventType,
            // Stripe's own clock, which is what event ordering must be based on.
            occurredAt: isset($payload['created'])
                ? Carbon::createFromTimestampUTC((int) $payload['created'])
                : null,
            request: $request,
        );

        return response()->json([
            'received' => true,
            'event' => $event->public_id,
            'status' => $event->status->value,
        ]);
    }
}
