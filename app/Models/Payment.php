<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Models\Concerns\HasPublicId;
use App\Support\Money;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property PaymentStatus $status
 * @property Provider $provider
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'provider' => Provider::class,
            'amount_minor' => 'integer',
            'refunded_amount_minor' => 'integer',
            'attempt' => 'integer',
            'probe_attempts' => 'integer',
            'last_event_rank' => 'integer',
            'requested_at' => 'datetime',
            'succeeded_at' => 'datetime',
            'failed_at' => 'datetime',
            'ambiguous_at' => 'datetime',
            'last_probed_at' => 'datetime',
            'last_event_at' => 'datetime',
            'provider_payload' => 'array',
        ];
    }

    /** @return BelongsTo<Order, Payment> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<Refund> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return HasMany<Dispute> */
    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount_minor, $this->currency_code);
    }

    public function refundedMoney(): Money
    {
        return Money::of($this->refunded_amount_minor, $this->currency_code);
    }

    /** How much can still be refunded, in the payment's own currency. */
    public function refundableMoney(): Money
    {
        return $this->money()->minus($this->refundedMoney());
    }

    /** Timed out on our side; the provider may or may not have charged. */
    public function isAmbiguous(): bool
    {
        return $this->ambiguous_at !== null && ! $this->status->isTerminal();
    }
}
