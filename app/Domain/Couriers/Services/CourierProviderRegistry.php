<?php

namespace App\Domain\Couriers\Services;

use App\Domain\Couriers\Contracts\CourierProviderInterface;
use App\Domain\Couriers\Providers\UnavailableCourierProvider;

/**
 * Registry of real courier adapters. Unknown keys resolve to UnavailableCourierProvider.
 */
class CourierProviderRegistry
{
    /** @var array<string, CourierProviderInterface> */
    private array $providers = [];

    public function register(CourierProviderInterface $provider): void
    {
        $this->providers[$provider->key()] = $provider;
    }

    public function get(string $key): CourierProviderInterface
    {
        return $this->providers[$key] ?? new UnavailableCourierProvider($key);
    }

    /**
     * @return list<string>
     */
    public function registeredKeys(): array
    {
        return array_keys($this->providers);
    }
}
