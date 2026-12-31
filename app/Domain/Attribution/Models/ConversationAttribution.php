<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConversationAttribution extends Model
{
    protected $fillable = [
        'business_id',
        'conversation_id',
        'platform',
        'source_type',
        'source_id',
        'ctwa_clid',
        'leadgen_id',
        'form_id',
        'campaign_id',
        'adset_id',
        'ad_id',
        'adgroup_id',
        'headline',
        'raw_referral',
        'observation_quality',
        'observed_at',
    ];

    protected function casts(): array
    {
        return [
            'raw_referral' => 'array',
            'observed_at' => 'datetime',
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

    public function orderLinks(): HasMany
    {
        return $this->hasMany(OrderAttribution::class);
    }
}
