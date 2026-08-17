<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Payments\Webhooks\WebhookProcessor;
use App\Support\CorrelationId;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * All webhook side effects happen here, never in the controller.
 *
 * The controller answers 200 in a few milliseconds; if this job fails, the
 * queue retries it with backoff and the event is still safely on disk. Failing
 * inside the controller instead would mean relying on the provider to redeliver
 * — and hoping it does so before someone asks why the order is still unpaid.
 */
class ProcessWebhookEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60, 300];
    }

    public function __construct(
        public readonly int $webhookEventId,
        public readonly ?string $correlationId = null,
    ) {}

    /** @return list<object> */
    public function middleware(): array
    {
        // Two events for the same webhook row must not run twice in parallel.
        // Cross-event ordering is handled by row locks in the state machine.
        return [(new WithoutOverlapping('webhook-event:'.$this->webhookEventId))->dontRelease()];
    }

    public function handle(WebhookProcessor $processor, CorrelationId $correlation): void
    {
        if ($this->correlationId !== null) {
            $correlation->set($this->correlationId);
        }

        $processor->process($this->webhookEventId);
    }
}
