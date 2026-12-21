<?php

namespace App\Domain\Couriers\Providers;

use App\Domain\Couriers\Contracts\CourierProviderInterface;
use App\Domain\Couriers\Data\CourierBookingRequest;
use App\Domain\Couriers\Data\CourierBookingResult;
use InvalidArgumentException;

/**
 * Honest placeholder when no real courier adapter is registered for a key.
 * Never invents bookings or tracking numbers.
 */
final class UnavailableCourierProvider implements CourierProviderInterface
{
    public function __construct(
        private readonly string $providerKey,
    ) {}

    public function key(): string
    {
        return $this->providerKey;
    }

    public function label(): string
    {
        return 'Unavailable courier ['.$this->providerKey.']';
    }

    public function validateCredentials(array $credentials): void
    {
        throw new InvalidArgumentException(
            'No documented courier adapter is registered for ['.$this->providerKey.'].'
        );
    }

    public function book(CourierBookingRequest $request): CourierBookingResult
    {
        return CourierBookingResult::failure(
            'No documented courier adapter is registered for ['.$this->providerKey.']. Booking refused.'
        );
    }

    public function track(string $providerShipmentId, array $credentials): array
    {
        throw new InvalidArgumentException(
            'No documented courier adapter is registered for ['.$this->providerKey.'].'
        );
    }
}
