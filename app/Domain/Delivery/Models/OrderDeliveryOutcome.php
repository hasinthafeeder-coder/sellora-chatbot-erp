<?php

namespace App\Domain\Delivery\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Orders\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Append-only delivery outcome (LD-12). Never updated or deleted by the app.
 */
class OrderDeliveryOutcome extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'outcome',
        'source',
        'recorded_by_user_id',
        'feeder_connection_id',
        'feeder_webhook_event_id',
        'corrects_outcome_id',
        'idempotency_key',
        'occurred_at',
        'reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'outcome' => DeliveryOutcome::class,
            'source' => DeliverySource::class,
            'occurred_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function recordedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function feederConnection(): BelongsTo
    {
        return $this->belongsTo(FeederConnection::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderDeliveryOutcomeLine::class);
    }

    /** The earlier outcome this void or re-delivery refers to. */
    public function correctsOutcome(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_outcome_id');
    }

    /** Voids and re-deliveries that refer to this outcome. */
    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrects_outcome_id');
    }
}
