<?php

namespace App\Domain\Billing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only follow-up history and audit trail for a subscription enquiry.
 */
class SubscriptionEnquiryEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'subscription_enquiry_id',
        'actor_user_id',
        'event_type',
        'from_status',
        'to_status',
        'note',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(SubscriptionEnquiry::class, 'subscription_enquiry_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
