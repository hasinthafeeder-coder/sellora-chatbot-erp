<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class MetaMarketingConnection extends Model
{
    protected $fillable = [
        'business_id',
        'status',
        'ad_account_id',
        'ad_account_name',
        'capi_dataset_id',
        'capi_waba_id',
        'capi_dataset_verified_at',
        'capi_enabled',
        'capi_enabled_at',
        'capi_enabled_by_user_id',
        'capi_last_error',
        'credentials_encrypted',
        'token_expires_at',
        'last_sync_at',
        'last_sync_cursor',
        'last_error',
        'metadata',
    ];

    protected $hidden = [
        'credentials_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'metadata' => 'array',
            'capi_dataset_verified_at' => 'datetime',
            'capi_enabled' => 'boolean',
            'capi_enabled_at' => 'datetime',
        ];
    }

    public function hasUsableToken(): bool
    {
        return $this->status !== 'disconnected'
            && (string) ($this->credentials()['access_token'] ?? '') !== '';
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function entities(): HasMany
    {
        return $this->hasMany(MetaAdEntity::class);
    }

    public function insightDays(): HasMany
    {
        return $this->hasMany(MetaAdInsightDay::class);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function storeCredentials(array $credentials): void
    {
        $this->credentials_encrypted = Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function credentials(): array
    {
        if ($this->credentials_encrypted === null || $this->credentials_encrypted === '') {
            return [];
        }

        $decoded = json_decode(Crypt::decryptString($this->credentials_encrypted), true);

        return is_array($decoded) ? $decoded : [];
    }
}
