<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Concerns\HasPublicId;
use App\Support\Money;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property OrderStatus $status
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'amount_minor' => 'integer',
            'base_amount_minor' => 'integer',
            'paid_amount_minor' => 'integer',
            'refunded_amount_minor' => 'integer',
            'exchange_rate' => 'string',
            'exchange_rate_date' => 'date',
            'metadata' => 'array',
        ];
    }

    /** @return HasMany<Payment> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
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

    /** @return HasMany<PaymentAuditLog> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(PaymentAuditLog::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount_minor, $this->currency_code);
    }

    public function baseMoney(): Money
    {
        return Money::of($this->base_amount_minor, $this->base_currency_code);
    }

    public function refundedMoney(): Money
    {
        return Money::of($this->refunded_amount_minor, $this->currency_code);
    }

    /** The payment that actually took the money, if any. */
    public function successfulPayment(): ?Payment
    {
        return $this->payments()
            ->where('status', PaymentStatus::Succeeded->value)
            ->latest('succeeded_at')
            ->first();
    }

    /**
     * A payment that is still in flight (or ambiguous after a timeout). Its
     * existence is what stops a second charge from being started.
     */
    public function openPayment(): ?Payment
    {
        return $this->payments()
            ->whereIn('status', array_map(
                fn (PaymentStatus $s) => $s->value,
                array_filter(PaymentStatus::cases(), fn (PaymentStatus $s) => $s->isInFlight())
            ))
            ->latest('id')
            ->first();
    }

    public function isFullyRefunded(): bool
    {
        return $this->refunded_amount_minor >= $this->paid_amount_minor
            && $this->paid_amount_minor > 0;
    }
}
