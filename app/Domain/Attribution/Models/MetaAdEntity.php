<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaAdEntity extends Model
{
    protected $fillable = [
        'business_id',
        'meta_marketing_connection_id',
        'entity_type',
        'external_id',
        'parent_external_id',
        'name',
        'status',
        'raw',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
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
