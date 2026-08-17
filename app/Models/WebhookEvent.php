<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Provider;
use App\Enums\WebhookEventStatus;
use App\Models\Concerns\HasPublicId;
use Database\Factories\WebhookEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookEvent extends Model
{
    /** @use HasFactory<WebhookEventFactory> */
    use HasFactory;

    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'provider' => Provider::class,
            'status' => WebhookEventStatus::class,
            'signature_verified' => 'boolean',
            'attempts' => 'integer',
            'occurred_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'payload' => 'array',
            'headers' => 'array',
        ];
    }

    /** @return BelongsTo<WebhookEvent, WebhookEvent> */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    /** @return BelongsTo<Order, WebhookEvent> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Payment, WebhookEvent> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isHandled(): bool
    {
        return in_array($this->status, [
            WebhookEventStatus::Processed,
            WebhookEventStatus::Duplicate,
            WebhookEventStatus::Superseded,
            WebhookEventStatus::Ignored,
        ], true);
    }
}
