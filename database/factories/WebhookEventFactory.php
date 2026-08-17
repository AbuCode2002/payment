<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Provider;
use App\Enums\WebhookEventStatus;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WebhookEvent> */
class WebhookEventFactory extends Factory
{
    protected $model = WebhookEvent::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'provider' => Provider::Stripe,
            'provider_event_id' => 'evt_'.Str::random(24),
            'event_type' => 'payment_intent.succeeded',
            'status' => WebhookEventStatus::Received,
            'signature_verified' => true,
            'occurred_at' => now(),
            'received_at' => now(),
            'payload' => [],
        ];
    }
}
