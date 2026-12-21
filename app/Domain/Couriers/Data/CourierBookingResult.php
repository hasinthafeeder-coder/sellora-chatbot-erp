<?php

namespace App\Domain\Couriers\Data;

final class CourierBookingResult
{
    /**
     * @param  array<string, mixed>  $providerResponse
     */
    public function __construct(
        public readonly bool $success,
        public readonly ?string $providerShipmentId = null,
        public readonly ?string $trackingNumber = null,
        public readonly ?string $trackingUrl = null,
        public readonly ?string $error = null,
        public readonly array $providerResponse = [],
    ) {}

    public static function failure(string $error, array $providerResponse = []): self
    {
        return new self(
            success: false,
            error: $error,
            providerResponse: $providerResponse,
        );
    }
}
