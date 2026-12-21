<?php

namespace App\Domain\Couriers\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Couriers\Data\CourierBookingRequest;
use App\Domain\Couriers\Models\CourierConnection;
use App\Domain\Couriers\Models\CourierShipment;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Idempotent courier booking against registered adapters only.
 * Delivery fee rules remain independent when no courier is connected.
 */
class CourierBookingService
{
    public function __construct(
        private readonly CourierProviderRegistry $registry,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function connect(Business $business, string $providerKey, array $credentials): CourierConnection
    {
        $provider = $this->registry->get($providerKey);
        $provider->validateCredentials($credentials);

        $connection = CourierConnection::query()->firstOrNew([
            'business_id' => $business->id,
            'provider' => $providerKey,
        ]);

        $connection->status = 'connected';
        $connection->last_error = null;
        $connection->last_checked_at = now();
        $connection->storeCredentials($credentials);
        $connection->metadata = array_merge($connection->metadata ?? [], [
            'provider_label' => $provider->label(),
            'connected_at' => now()->toIso8601String(),
        ]);
        $connection->save();

        return $connection->refresh();
    }

    public function disconnect(Business $business, string $providerKey): CourierConnection
    {
        $connection = CourierConnection::query()
            ->where('business_id', $business->id)
            ->where('provider', $providerKey)
            ->first();

        if ($connection === null) {
            throw new InvalidArgumentException('Courier connection not found.');
        }

        $connection->status = 'disconnected';
        $connection->credentials_encrypted = null;
        $connection->last_error = null;
        $connection->save();

        return $connection->refresh();
    }

    /**
     * @param  array<string, mixed>  $destination
     */
    public function book(
        Business $business,
        string $providerKey,
        string $idempotencyKey,
        array $destination,
        ?Order $order = null,
    ): CourierShipment {
        if ($order !== null && (int) $order->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Order does not belong to this business.');
        }

        $connection = CourierConnection::query()
            ->where('business_id', $business->id)
            ->where('provider', $providerKey)
            ->where('status', 'connected')
            ->first();

        if ($connection === null) {
            throw new InvalidArgumentException('Courier ['.$providerKey.'] is not connected.');
        }

        $existing = CourierShipment::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($business, $connection, $providerKey, $idempotencyKey, $destination, $order): CourierShipment {
            $race = CourierShipment::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($race !== null) {
                return $race;
            }

            $shipment = CourierShipment::query()->create([
                'business_id' => $business->id,
                'courier_connection_id' => $connection->id,
                'order_id' => $order?->id,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending',
                'request_snapshot' => [
                    'destination' => $destination,
                    // Never persist credentials.
                ],
            ]);

            $provider = $this->registry->get($providerKey);
            $result = $provider->book(new CourierBookingRequest(
                idempotencyKey: $idempotencyKey,
                credentials: $connection->credentials(),
                destination: $destination,
                orderId: $order?->id,
                reference: $order !== null ? 'order:'.$order->id : null,
            ));

            if (! $result->success) {
                $shipment->status = 'failed';
                $shipment->last_error = $result->error;
                $shipment->provider_response = $this->redact($result->providerResponse);
                $shipment->save();

                $connection->last_error = $result->error;
                $connection->save();

                return $shipment->refresh();
            }

            if ($result->providerShipmentId === null && $result->trackingNumber === null) {
                $shipment->status = 'failed';
                $shipment->last_error = 'Provider returned success without shipment or tracking identifiers.';
                $shipment->provider_response = $this->redact($result->providerResponse);
                $shipment->save();

                return $shipment->refresh();
            }

            $shipment->status = 'booked';
            $shipment->provider_shipment_id = $result->providerShipmentId;
            $shipment->tracking_number = $result->trackingNumber;
            $shipment->tracking_url = $result->trackingUrl;
            $shipment->provider_response = $this->redact($result->providerResponse);
            $shipment->booked_at = now();
            $shipment->last_error = null;
            $shipment->save();

            return $shipment->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function redact(array $payload): array
    {
        foreach (['token', 'secret', 'password', 'access_token', 'api_key', 'authorization'] as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = '[redacted]';
            }
        }

        return $payload;
    }
}
