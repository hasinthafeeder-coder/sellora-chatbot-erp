<?php

namespace App\Domain\Commerce\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Commerce\Enums\CommerceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class CommerceConnection extends Model
{
    protected $fillable = [
        'business_id',
        'provider',
        'status',
        'shop_domain',
        'credentials_encrypted',
        'webhook_secret',
        'webhook_endpoint_token',
        'last_sync_at',
        'last_error',
        'metadata',
    ];

    protected $hidden = [
        'credentials_encrypted',
        'webhook_secret',
        'webhook_endpoint_token',
    ];

    protected function casts(): array
    {
        return [
            'provider' => CommerceProvider::class,
            'last_sync_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function syncEvents(): HasMany
    {
        return $this->hasMany(CommerceSyncEvent::class);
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
