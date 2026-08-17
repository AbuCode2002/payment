<?php

declare(strict_types=1);

namespace App\Payments\Providers;

use App\Enums\Provider;
use App\Payments\Contracts\PaymentProviderInterface;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

class ProviderRegistry
{
    /** @param array<string, class-string<PaymentProviderInterface>> $map */
    public function __construct(
        private readonly Container $container,
        private readonly array $map,
    ) {}

    public function get(Provider $provider): PaymentProviderInterface
    {
        $class = $this->map[$provider->value]
            ?? throw new InvalidArgumentException("No implementation registered for provider [{$provider->value}].");

        return $this->container->make($class);
    }

    public function default(): PaymentProviderInterface
    {
        return $this->get(Provider::from((string) config('payments.default_provider')));
    }

    /** @return array<string, PaymentProviderInterface> */
    public function all(): array
    {
        $resolved = [];

        foreach (array_keys($this->map) as $name) {
            $resolved[$name] = $this->get(Provider::from($name));
        }

        return $resolved;
    }
}
