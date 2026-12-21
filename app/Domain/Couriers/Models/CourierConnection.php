<?php

namespace App\Domain\Couriers\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class CourierConnection extends Model
{
    protected $fillable = [
        'business_id',
        'provider',
        'status',
        'credentials_encrypted',
        'last_checked_at',
        'last_error',
        'metadata',
    ];

    protected $hidden = [
        'credentials_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'last_checked_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(CourierShipment::class);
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
