<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'rate' => 'string',
            'rate_date' => 'date',
            'fetched_at' => 'datetime',
        ];
    }

    /** @param  Builder<ExchangeRate>  $query */
    public function scopePair(Builder $query, string $base, string $quote): Builder
    {
        return $query->where('base_code', strtoupper($base))
            ->where('quote_code', strtoupper($quote));
    }
}
