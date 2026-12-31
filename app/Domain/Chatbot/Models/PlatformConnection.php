<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant-owned messaging platform connection.
 *
 * Credentials are encrypted at rest and never exposed via serialization or UI.
 */
class PlatformConnection extends Model
{
    protected $fillable = [
        'business_id',
        'platform',
        'external_account_id',
        'meta_user_id',
        'display_name',
        'status',
        'verification_status',
        'credentials',
        'token_expires_at',
        'webhook_subscribed',
        'outbound_enabled',
        'provider_metadata',
        'granted_scopes',
        'last_checked_at',
        'last_verified_at',
        'last_error_category',
        'disconnected_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'credentials',
    ];

    protected function casts(): array
    {
        return [
            'platform' => PlatformIdentifier::class,
            'status' => PlatformConnectionStatus::class,
            'credentials' => 'encrypted:array',
            'token_expires_at' => 'datetime',
            'webhook_subscribed' => 'boolean',
            'outbound_enabled' => 'boolean',
            'provider_metadata' => 'array',
            'granted_scopes' => 'array',
            'last_checked_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function allowsOutboundDispatch(): bool
    {
        return $this->isSuccessfullyConnected() && (bool) $this->outbound_enabled;
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function isSuccessfullyConnected(): bool
    {
        return $this->status instanceof PlatformConnectionStatus
            && $this->status->isSuccessfullyConnected();
    }
}
