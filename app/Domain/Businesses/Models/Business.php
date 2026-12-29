<?php

namespace App\Domain\Businesses\Models;

use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BusinessBillingPlanAssignment;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Models\Product;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Business extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'currency',
        'timezone',
        'is_active',
        'billing_owner_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function billingOwner(): BelongsTo
    {
        return $this->belongsTo(BillingOwner::class, 'billing_owner_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(BusinessMembership::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'business_memberships')
            ->withPivot(['id', 'role', 'is_active'])
            ->withTimestamps();
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function chatbotSetting(): HasOne
    {
        return $this->hasOne(ChatbotSetting::class);
    }

    public function businessKnowledge(): HasOne
    {
        return $this->hasOne(BusinessKnowledge::class);
    }

    public function platformConnections(): HasMany
    {
        return $this->hasMany(PlatformConnection::class);
    }

    public function feederConnections(): HasMany
    {
        return $this->hasMany(FeederConnection::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function billingPlanAssignments(): HasMany
    {
        return $this->hasMany(BusinessBillingPlanAssignment::class);
    }

    /**
     * Explicit admin overrides only; read effective access via ModuleEntitlementService.
     */
    public function moduleEntitlements(): HasMany
    {
        return $this->hasMany(BusinessModuleEntitlement::class);
    }
}
