<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Billing owner for centralized Stripe subscription + shared AI credit account.
 *
 * Distinct from ordinary business membership: membership grants workspace access;
 * only the billing owner (owner_user_id) may manage subscription/payment/credits.
 */
class BillingOwner extends Model
{
    protected $fillable = [
        'owner_user_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function ownerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function businesses(): HasMany
    {
        return $this->hasMany(Business::class, 'billing_owner_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(BillingSubscription::class, 'billing_owner_id');
    }

    public function creditAllocations(): HasMany
    {
        return $this->hasMany(BillingCreditAllocation::class, 'billing_owner_id');
    }

    public function stripeCustomers(): HasMany
    {
        return $this->hasMany(BillingStripeCustomer::class, 'billing_owner_id');
    }
}
