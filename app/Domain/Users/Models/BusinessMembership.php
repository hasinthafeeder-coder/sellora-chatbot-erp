<?php

namespace App\Domain\Users\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Users\Enums\BusinessRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessMembership extends Model
{
    protected $fillable = [
        'business_id',
        'user_id',
        'role',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Null for role values that are not in use. Those members get no access.
     */
    public function businessRole(): ?BusinessRole
    {
        return BusinessRole::tryFrom((string) $this->role);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
