<?php

namespace App\Domain\Integrations\Feeder\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventStatus;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Authenticated inbound Feeder webhook event (inbox). The payload holds only
 * allow-listed contract fields; headers and secrets are never stored.
 */
class FeederWebhookEvent extends Model
{
    protected $fillable = [
        'feeder_connection_id',
        'business_id',
        'external_event_id',
        'event_type',
        'status',
        'error_code',
        'order_reference',
        'order_id',
        'payload',
        'payload_hash',
        'attempts',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => FeederWebhookEventStatus::class,
            'payload' => 'array',
            'attempts' => 'integer',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function feederConnection(): BelongsTo
    {
        return $this->belongsTo(FeederConnection::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
