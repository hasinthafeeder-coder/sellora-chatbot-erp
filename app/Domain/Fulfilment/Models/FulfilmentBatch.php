<?php

namespace App\Domain\Fulfilment\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Fulfilment\Enums\FulfilmentBatchStatus;
use App\Domain\Orders\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FulfilmentBatch extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'status',
        'created_by_user_id',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => FulfilmentBatchStatus::class,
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

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(FulfilmentBatchLine::class);
    }
}
