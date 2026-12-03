<?php

namespace App\Domain\Payments\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\OrderPaymentMethod;
use App\Domain\Payments\Enums\OrderPaymentStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPayment extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'method',
        'status',
        'amount',
        'currency',
        'reference',
        'recorded_by_user_id',
        'decided_by_user_id',
        'evidence_path',
        'evidence_original_name',
        'decision_notes',
        'paid_at',
        'decided_at',
        'idempotency_key',
    ];

    /**
     * Private storage path is never serialised to clients.
     *
     * @var list<string>
     */
    protected $hidden = ['evidence_path'];

    protected function casts(): array
    {
        return [
            'method' => OrderPaymentMethod::class,
            'status' => OrderPaymentStatus::class,
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'decided_at' => 'datetime',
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

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
