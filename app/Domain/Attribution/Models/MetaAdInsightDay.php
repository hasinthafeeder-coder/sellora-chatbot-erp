<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaAdInsightDay extends Model
{
    protected $fillable = [
        'business_id',
        'meta_marketing_connection_id',
        'insight_date',
        'level',
        'external_id',
        'campaign_id',
        'adset_id',
        'ad_id',
        'spend',
        'impressions',
        'clicks',
        'currency',
        'raw',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'insight_date' => 'date',
            'spend' => 'decimal:2',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'raw' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(MetaMarketingConnection::class, 'meta_marketing_connection_id');
    }
}
