<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformWebhookEvent extends Model
{
    protected $table = 'platform_webhook_events';

    protected $fillable = [
        'platform',
        'platform_connection_id',
        'business_id',
        'provider_event_id',
        'dedupe_key',
        'status',
        'headers',
        'payload',
        'error_message',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'platform' => PlatformIdentifier::class,
            'headers' => 'array',
            'payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(PlatformConnection::class, 'platform_connection_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
