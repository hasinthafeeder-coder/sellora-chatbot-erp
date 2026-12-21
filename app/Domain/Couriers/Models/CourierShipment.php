<?php

namespace App\Domain\Couriers\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourierShipment extends Model
{
    protected $fillable = [
        'business_id',
        'courier_connection_id',
        'order_id',
        'idempotency_key',
        'status',
        'provider_shipment_id',
        'tracking_number',
        'tracking_url',
        'request_snapshot',
        'provider_response',
        'last_error',
        'booked_at',
    ];

    protected function casts(): array
    {
        return [
            'request_snapshot' => 'array',
            'provider_response' => 'array',
            'booked_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(CourierConnection::class, 'courier_connection_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
