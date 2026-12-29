<?php

namespace App\Domain\Businesses\Models;

use App\Domain\Businesses\Enums\BusinessModule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessModuleEntitlement extends Model
{
    protected $fillable = [
        'business_id',
        'module',
        'is_enabled',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'module' => BusinessModule::class,
            'is_enabled' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
