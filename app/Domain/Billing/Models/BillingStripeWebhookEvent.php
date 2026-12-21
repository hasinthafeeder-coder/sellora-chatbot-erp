<?php

namespace App\Domain\Billing\Models;

use Illuminate\Database\Eloquent\Model;

class BillingStripeWebhookEvent extends Model
{
    protected $fillable = [
        'stripe_event_id',
        'type',
        'processing_status',
        'related_checkout_session_id',
        'related_purchase_id',
        'error_message',
        'payload_summary',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_summary' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
