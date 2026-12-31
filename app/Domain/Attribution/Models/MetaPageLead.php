<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaPageLead extends Model
{
    protected $fillable = [
        'business_id',
        'page_id',
        'leadgen_id',
        'form_id',
        'ad_id',
        'adgroup_id',
        'lead_created_at',
        'full_name',
        'phone',
        'email',
        'raw_webhook',
        'raw_lead',
        'conversation_id',
        'retrieval_status',
    ];

    protected function casts(): array
    {
        return [
            'lead_created_at' => 'datetime',
            'raw_webhook' => 'array',
            'raw_lead' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
