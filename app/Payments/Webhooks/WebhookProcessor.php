<?php

declare(strict_types=1);

namespace App\Payments\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Models\WebhookEvent;
use App\Payments\Services\PaymentAuditLogger;
use InvalidArgumentException;
use Throwable;

class WebhookProcessor
{
    /** @param array<string, WebhookEventHandler> $handlers keyed by provider value */
    public function __construct(
        private readonly array $handlers,
        private readonly PaymentAuditLogger $audit,
    ) {}

    public function process(int $webhookEventId): WebhookEventStatus
    {
        $event = WebhookEvent::find($webhookEventId);

        if ($event === null) {
            return WebhookEventStatus::Failed;
        }

        // Already settled — a redelivered job must be as harmless as a
        // redelivered webhook.
        if ($event->isHandled()) {
            return $event->status;
        }

        $event->update([
            'status' => WebhookEventStatus::Processing,
            'attempts' => $event->attempts + 1,
        ]);

        $handler = $this->handlers[$event->provider->value]
            ?? throw new InvalidArgumentException("No webhook handler registered for [{$event->provider->value}].");

        try {
            $outcome = $handler->handle($event);
        } catch (Throwable $e) {
            $event->update([
                'status' => WebhookEventStatus::Failed,
                'error' => $e->getMessage(),
            ]);

            $this->audit->record(
                action: 'webhook.processing_failed',
                event: $event,
                actor: 'webhook:'.$event->provider->value,
                context: ['error' => $e->getMessage(), 'attempt' => $event->attempts],
            );

            // Rethrow so the queue applies its backoff and, eventually, parks
            // the job in failed_jobs where a human can see it.
            throw $e;
        }

        $event->update([
            'status' => $outcome,
            'processed_at' => now(),
            'error' => null,
        ]);

        $this->audit->record(
            action: 'webhook.processed',
            event: $event->refresh(),
            actor: 'webhook:'.$event->provider->value,
            context: ['outcome' => $outcome->value, 'event_type' => $event->event_type],
        );

        return $outcome;
    }
}
