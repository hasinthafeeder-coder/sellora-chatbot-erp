<?php

namespace Tests\Feature\Couriers;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Couriers\Contracts\CourierProviderInterface;
use App\Domain\Couriers\Data\CourierBookingRequest;
use App\Domain\Couriers\Data\CourierBookingResult;
use App\Domain\Couriers\Services\CourierBookingService;
use App\Domain\Couriers\Services\CourierProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourierBookingTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_provider_cannot_connect_or_invent_tracking(): void
    {
        $business = app(BusinessService::class)->create(['name' => 'Courier Shop', 'slug' => 'courier-shop']);
        $service = app(CourierBookingService::class);

        $this->expectException(\InvalidArgumentException::class);
        $service->connect($business, 'made_up_courier', ['api_key' => 'x']);
    }

    public function test_registered_provider_booking_is_idempotent_and_redacts_secrets(): void
    {
        $business = app(BusinessService::class)->create(['name' => 'Courier Shop 2', 'slug' => 'courier-shop-2']);

        $fake = new class implements CourierProviderInterface
        {
            public function key(): string
            {
                return 'test_courier';
            }

            public function label(): string
            {
                return 'Test Courier';
            }

            public function validateCredentials(array $credentials): void
            {
                if (($credentials['api_key'] ?? '') === '') {
                    throw new \InvalidArgumentException('api_key required');
                }
            }

            public function book(CourierBookingRequest $request): CourierBookingResult
            {
                return new CourierBookingResult(
                    success: true,
                    providerShipmentId: 'ship-1',
                    trackingNumber: 'TRK-1',
                    trackingUrl: 'https://example.test/TRK-1',
                    providerResponse: ['ok' => true, 'access_token' => 'secret'],
                );
            }

            public function track(string $providerShipmentId, array $credentials): array
            {
                return ['status' => 'in_transit', 'tracking_number' => 'TRK-1', 'raw' => []];
            }
        };

        $registry = app(CourierProviderRegistry::class);
        $registry->register($fake);

        $service = app(CourierBookingService::class);
        $service->connect($business, 'test_courier', ['api_key' => 'k']);

        $first = $service->book($business, 'test_courier', 'idem-1', [
            'postal_code' => '10100',
            'address' => 'Colombo',
        ]);
        $second = $service->book($business, 'test_courier', 'idem-1', [
            'postal_code' => '10100',
            'address' => 'Colombo',
        ]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('booked', $first->status);
        $this->assertSame('TRK-1', $first->tracking_number);
        $this->assertSame('[redacted]', $first->provider_response['access_token'] ?? null);
    }
}
