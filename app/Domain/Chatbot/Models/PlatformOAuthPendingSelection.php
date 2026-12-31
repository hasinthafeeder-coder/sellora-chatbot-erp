<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Short-lived encrypted store for Meta Page / IG asset selection after OAuth.
 *
 * Assets payload may include page tokens — encrypted at rest; never logged or serialized to UI.
 */
class PlatformOAuthPendingSelection extends Model
{
    protected $table = 'platform_oauth_pending_selections';

    protected $fillable = [
        'selection_token',
        'business_id',
        'user_id',
        'meta_user_id',
        'platform',
        'assets',
        'expires_at',
        'consumed_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'assets',
    ];

    protected function casts(): array
    {
        return [
            'platform' => PlatformIdentifier::class,
            'assets' => 'encrypted:array',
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
