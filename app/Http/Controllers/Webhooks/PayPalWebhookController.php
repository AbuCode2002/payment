<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Enums\Provider;
use App\Payments\Webhooks\WebhookIngestor;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayPalWebhookController
{
    public function __construct(private readonly WebhookIngestor $ingestor) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = (array) $request->json()->all();

        $eventId = (string) ($payload['id'] ?? '');
        $eventType = (string) ($payload['event_type'] ?? '');

        if ($eventId === '' || $eventType === '') {
            return response()->json(['error' => 'malformed_event'], 400);
        }

        $event = $this->ingestor->ingest(
            provider: Provider::PayPal,
            payload: $payload,
            providerEventId: $eventId,
            eventType: $eventType,
            occurredAt: isset($payload['create_time'])
                ? Carbon::parse((string) $payload['create_time'])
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
