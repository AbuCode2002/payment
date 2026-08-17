<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * One id that follows a payment across the HTTP request, the queued job and
 * every log line and audit row they produce. Without it, reconstructing an
 * incident means guessing which log lines belong together.
 */
class CorrelationId
{
    private ?string $value = null;

    public function get(): string
    {
        return $this->value ??= (string) Str::uuid();
    }

    public function set(?string $value): void
    {
        $this->value = $value;
    }
}
