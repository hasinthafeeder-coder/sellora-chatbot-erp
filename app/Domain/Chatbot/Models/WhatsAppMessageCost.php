<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Message;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppMessageCost extends Model
{
    protected $table = 'whatsapp_message_costs';

    protected $fillable = [
        'business_id',
        'message_id',
        'platform_connection_id',
        'provider_message_id',
        'billable',
        'pricing_model',
        'pricing_type',
        'pricing_category',
        'pricing_subtype',
        'provider_status',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'billable' => 'boolean',
            'recorded_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(PlatformConnection::class, 'platform_connection_id');
    }
}
