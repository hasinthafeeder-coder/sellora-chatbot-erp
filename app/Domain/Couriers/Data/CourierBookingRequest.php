<?php

namespace App\Domain\Couriers\Data;

/**
 * @phpstan-type Credentials array<string, mixed>
 */
final class CourierBookingRequest
{
    /**
     * @param  Credentials  $credentials
     * @param  array<string, mixed>  $destination
     */
    public function __construct(
        public readonly string $idempotencyKey,
        public readonly array $credentials,
        public readonly array $destination,
        public readonly ?int $orderId = null,
        public readonly ?string $reference = null,
    ) {}
}
