<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Provider;
use App\Enums\RefundStatus;
use App\Models\Concerns\HasPublicId;
use App\Support\Money;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasFactory;

    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => RefundStatus::class,
            'provider' => Provider::class,
            'amount_minor' => 'integer',
            'last_event_rank' => 'integer',
            'succeeded_at' => 'datetime',
            'failed_at' => 'datetime',
            'last_event_at' => 'datetime',
            'provider_payload' => 'array',
        ];
    }

    /** @return BelongsTo<Payment, Refund> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Order, Refund> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount_minor, $this->currency_code);
    }
}
