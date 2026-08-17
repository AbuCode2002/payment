<?php

declare(strict_types=1);

namespace App\Payments\Exceptions;

use App\Enums\Provider;
use RuntimeException;
use Throwable;

class ProviderException extends RuntimeException
{
    public function __construct(
        public readonly Provider $provider,
        string $message,
        public readonly ?string $providerCode = null,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
