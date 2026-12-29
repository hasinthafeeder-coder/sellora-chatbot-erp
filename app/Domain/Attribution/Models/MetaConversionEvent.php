<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaConversionEvent extends Model
{
    public const KIND_ORDER_DELIVERED = 'order_delivered';

    public const EVENT_PURCHASE = 'Purchase';

    protected $fillable = [
        'business_id',
        'order_id',
        'event_kind',
        'event_name',
        'event_id',
        'status',
        'value',
        'currency',
        'event_time',
        'attempts',
        'next_attempt_at',
        'last_attempt_at',
        'locked_until',
        'claim_token',
        'status_reason',
        'last_error_code',
        'last_error',
        'dataset_id',
        'provider_response',
        'sent_at',
        'failed_at',
        'cancelled_at',
    ];

    protected $hidden = [
        'claim_token',
    ];

    protected function casts(): array
    {
        return [
            'status' => MetaConversionEventStatus::class,
            'value' => 'decimal:2',
            'event_time' => 'datetime',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'locked_until' => 'datetime',
            'provider_response' => 'array',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public static function eventIdFor(int $businessId, int $orderId, string $kind): string
    {
        return sprintf('sellora-%d-order-%d-%s', $businessId, $orderId, str_replace('_', '-', $kind));
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
