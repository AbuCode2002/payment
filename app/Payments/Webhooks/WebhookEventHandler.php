<?php

declare(strict_types=1);

namespace App\Payments\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Models\WebhookEvent;

interface WebhookEventHandler
{
    /**
     * Apply the event and report what happened to it: Processed, Ignored (an
     * event type we knowingly do not care about) or Superseded (valid, but it
     * describes a state we have already moved past).
     */
    public function handle(WebhookEvent $event): WebhookEventStatus;
}
