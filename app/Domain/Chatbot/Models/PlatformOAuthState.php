<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformOAuthState extends Model
{
    protected $table = 'platform_oauth_states';

    protected $fillable = [
        'state',
        'business_id',
        'user_id',
        'platform',
        'redirect_path',
        'expires_at',
        'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'platform' => PlatformIdentifier::class,
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        return $this->consumed_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }
}
