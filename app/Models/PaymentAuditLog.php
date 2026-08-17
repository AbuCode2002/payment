<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Append-only. Updating or deleting an audit row throws — if the history can be
 * rewritten it is not an audit log, it is a status column with extra steps.
 */
class PaymentAuditLog extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'amount_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('payment_audit_logs is append-only; audit rows cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('payment_audit_logs is append-only; audit rows cannot be deleted.');
        });
    }
}
