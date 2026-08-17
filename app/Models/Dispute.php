<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DisputeStatus;
use App\Enums\Provider;
use App\Models\Concerns\HasPublicId;
use App\Support\Money;
use Database\Factories\DisputeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Dispute extends Model
{
    /** @use HasFactory<DisputeFactory> */
    use HasFactory;

    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DisputeStatus::class,
            'provider' => Provider::class,
            'amount_minor' => 'integer',
            'last_event_rank' => 'integer',
            'evidence_due_at' => 'datetime',
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
            'last_event_at' => 'datetime',
            'provider_payload' => 'array',
        ];
    }

    /** @return BelongsTo<Payment, Dispute> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Order, Dispute> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount_minor, $this->currency_code);
    }
}
