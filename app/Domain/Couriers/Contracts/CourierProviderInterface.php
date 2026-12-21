<?php

namespace App\Domain\Couriers\Contracts;

use App\Domain\Couriers\Data\CourierBookingRequest;
use App\Domain\Couriers\Data\CourierBookingResult;

/**
 * Reusable courier provider adapter.
 *
 * Implementations must call real documented provider APIs (or test doubles).
 * They must never invent tracking numbers or booking confirmations.
 */
interface CourierProviderInterface
{
    public function key(): string;

    public function label(): string;

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function validateCredentials(array $credentials): void;

    public function book(CourierBookingRequest $request): CourierBookingResult;

    /**
     * @return array{status: string, tracking_number: ?string, raw: array<string, mixed>}
     */
    public function track(string $providerShipmentId, array $credentials): array;
}
