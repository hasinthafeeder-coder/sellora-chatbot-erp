<?php

namespace App\Domain\Integrations\Feeder\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant-owned Feeder company connection.
 *
 * Grant tokens are encrypted at rest and never exposed via serialization or UI.
 * Technical connection status is independent of Feeder eligibility / package status.
 */
class FeederConnection extends Model
{
    protected $fillable = [
        'business_id',
        'grant_uuid',
        'grant_token',
        'feeder_company_uuid',
        'external_business_id',
        'environment_namespace',
        'external_tenant_id',
        'status',
        'company_name',
        'scopes',
        'authorized_at',
        'expires_at',
        'last_verified_at',
        'last_eligibility_status',
        'last_eligibility_reason_codes',
        'last_eligibility_hints',
        'last_eligibility_at',
        'revoked_at',
        'revocation_reason',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'grant_token',
    ];

    protected function casts(): array
    {
        return [
            'status' => FeederConnectionStatus::class,
            'grant_token' => 'encrypted',
            'scopes' => 'array',
            'last_eligibility_reason_codes' => 'array',
            'last_eligibility_hints' => 'array',
            'authorized_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'last_eligibility_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function isTechnicallyConnected(): bool
    {
        return $this->status instanceof FeederConnectionStatus
            && $this->status->isTechnicallyConnected()
            && $this->revoked_at === null;
    }

    /**
     * Inbound webhooks additionally require an unexpired grant (null = no expiry).
     */
    public function isGrantUsable(): bool
    {
        return $this->isTechnicallyConnected()
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
