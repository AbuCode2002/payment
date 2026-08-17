<?php

declare(strict_types=1);

namespace App\Payments\Webhooks;

use App\Enums\Provider;
use App\Enums\WebhookEventStatus;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Payments\Services\PaymentAuditLogger;
use App\Support\CorrelationId;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * Persist first, process later.
 *
 * The controller's only job is to get the event onto durable storage and answer
 * 200 quickly — providers time out fast and punish slow endpoints by retrying,
 * which turns a slow handler into a thundering herd of duplicates.
 *
 * Deduplication is enforced by the unique index on (provider, provider_event_id),
 * not by a SELECT-then-INSERT check, so two simultaneous deliveries of the same
 * event cannot both win.
 */
class WebhookIngestor
{
    public function __construct(
        private readonly PaymentAuditLogger $audit,
        private readonly CorrelationId $correlationId,
    ) {}

    /** @param array<string, mixed> $payload */
    public function ingest(
        Provider $provider,
        array $payload,
        string $providerEventId,
        string $eventType,
        ?CarbonInterface $occurredAt,
        ?Request $request = null,
    ): WebhookEvent {
        $attributes = [
            'provider' => $provider,
            'event_type' => $eventType,
            'status' => WebhookEventStatus::Received,
            'signature_verified' => true,
            'occurred_at' => $occurredAt,
            'received_at' => now(),
            'payload' => $payload,
            'headers' => $request !== null ? $this->safeHeaders($request) : null,
            'correlation_id' => $this->correlationId->get(),
        ];

        try {
            $event = WebhookEvent::create(array_merge($attributes, ['provider_event_id' => $providerEventId]));
        } catch (UniqueConstraintViolationException) {
            return $this->recordRedelivery($provider, $providerEventId, $attributes);
        }

        $this->audit->record(
            action: 'webhook.received',
            event: $event,
            actor: 'webhook:'.$provider->value,
            context: ['event_type' => $eventType, 'provider_event_id' => $providerEventId],
        );

        // Marked queued *before* dispatch: on a synchronous connection the job
        // runs inside dispatch(), and writing the status afterwards would stomp
        // on the outcome the handler just recorded.
        $event->update(['status' => WebhookEventStatus::Queued]);

        ProcessWebhookEvent::dispatch($event->id, $this->correlationId->get())
            ->onQueue((string) config('payments.queues.webhooks'));

        return $event->refresh();
    }

    /**
     * A repeat delivery of an event we already have.
     *
     * We keep the redelivery as its own row (suffixed id, linked back to the
     * original) instead of dropping it on the floor: during an incident, "how
     * many times did Stripe send us this and when" is exactly the question you
     * need answered. Crucially, no job is dispatched, so no state moves.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function recordRedelivery(Provider $provider, string $providerEventId, array $attributes): WebhookEvent
    {
        $original = WebhookEvent::where('provider', $provider->value)
            ->where('provider_event_id', $providerEventId)
            ->firstOrFail();

        $original->increment('attempts');

        // The original row is delivery #1, so the first redelivery is #2.
        $deliveryNumber = 2 + WebhookEvent::where('provider', $provider->value)
            ->where('duplicate_of_id', $original->id)
            ->count();

        $duplicate = WebhookEvent::create(array_merge($attributes, [
            'provider_event_id' => $providerEventId.'#'.$deliveryNumber,
            'status' => WebhookEventStatus::Duplicate,
            'duplicate_of_id' => $original->id,
            'order_id' => $original->order_id,
            'payment_id' => $original->payment_id,
            'processed_at' => now(),
        ]));

        $this->audit->record(
            action: 'webhook.duplicate_ignored',
            event: $duplicate,
            actor: 'webhook:'.$provider->value,
            context: [
                'provider_event_id' => $providerEventId,
                'original_event' => $original->public_id,
                'original_status' => $original->status->value,
                'delivery_number' => $deliveryNumber,
                'effect' => 'none — state was already applied by the first delivery',
            ],
        );

        return $duplicate;
    }

    /**
     * Signature headers are useful forensics, cookies and auth headers are a
     * liability. Keep the first, never store the second.
     *
     * @return array<string, string>
     */
    private function safeHeaders(Request $request): array
    {
        $keep = [
            'stripe-signature',
            'paypal-transmission-id',
            'paypal-transmission-time',
            'paypal-cert-url',
            'paypal-auth-algo',
            'user-agent',
            'content-type',
        ];

        $headers = [];

        foreach ($keep as $name) {
            if ($request->hasHeader($name)) {
                $headers[$name] = (string) $request->header($name);
            }
        }

        return $headers;
    }
}
