<?php

namespace App\Domain\Businesses\Services;

use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Services\ChatbotAutomationGate;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class BusinessService
{
    public function __construct(
        private readonly BillingOwnerService $billingOwners,
        private readonly ChatbotAutomationGate $automationGate,
    ) {}

    /**
     * @param  array{name: string, slug?: string, currency?: string, timezone?: string, is_active?: bool}  $attributes
     */
    public function create(array $attributes): Business
    {
        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('Business name is required.');
        }

        $slug = $attributes['slug'] ?? Str::slug($name);

        if ($slug === '') {
            throw new InvalidArgumentException('Business slug could not be derived from the name.');
        }

        return Business::query()->create([
            'name' => $name,
            'slug' => $slug,
            'currency' => $attributes['currency'] ?? 'LKR',
            'timezone' => $attributes['timezone'] ?? 'Asia/Colombo',
            'is_active' => $attributes['is_active'] ?? true,
            'billing_owner_id' => $attributes['billing_owner_id'] ?? null,
        ]);
    }

    /**
     * Exclusive row lock for fingerprint-affecting writers and chatbot activation.
     *
     * Lock order (deadlock avoidance): businesses → business_knowledge → products →
     * product_variants → chatbot_settings. Callers must already be inside a transaction.
     * Authorization remains at the HTTP/policy boundary — this only serializes writes.
     */
    public function lockForUpdate(Business $business): Business
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Business write lock requires an open database transaction.');
        }

        $locked = Business::query()
            ->whereKey($business->id)
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            throw new InvalidArgumentException('Business was not found for write locking.');
        }

        return $locked;
    }

    /**
     * Update only the business display name.
     *
     * Does not mutate slug, currency, timezone, or is_active.
     * Authorization belongs at the HTTP/policy boundary — callers must authorize first.
     * Takes the shared businesses row lock so identity changes serialize with the knowledge gate.
     */
    public function updateName(Business $business, string $name): Business
    {
        $name = trim($name);

        if ($name === '') {
            throw new InvalidArgumentException('Business name is required.');
        }

        return DB::transaction(function () use ($business, $name): Business {
            $locked = $this->lockForUpdate($business);
            $locked->name = $name;
            $locked->save();

            return $locked->refresh();
        });
    }

    public function addMembership(
        Business $business,
        User $user,
        string $role,
        bool $isActive = true,
    ): BusinessMembership {
        $role = trim($role);

        if ($role === '') {
            throw new InvalidArgumentException('Membership role is required.');
        }

        return BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => $isActive,
        ]);
    }

    /**
     * Create a business and attach the creator as an active member.
     *
     * Role values must come from the locked Sellora business rules (not defined in-repo yet).
     *
     * @param  array{name: string, slug?: string, currency?: string, timezone?: string, is_active?: bool}  $attributes
     */
    public function createWithMembership(User $creator, array $attributes, string $creatorRole): Business
    {
        return DB::transaction(function () use ($creator, $attributes, $creatorRole): Business {
            $owner = $this->billingOwners->resolveOrCreateForUser($creator);
            $business = $this->create(array_merge($attributes, [
                'billing_owner_id' => $owner->id,
            ]));
            $this->addMembership($business, $creator, $creatorRole);

            return $business;
        });
    }

    public function userHasActiveMembership(User $user, Business $business): bool
    {
        return BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Active businesses the user may operate in (active membership + active business).
     *
     * @return Collection<int, Business>
     */
    public function activeBusinessesForUser(User $user): Collection
    {
        return Business::query()
            ->where('is_active', true)
            ->whereHas(
                'memberships',
                fn ($query) => $query
                    ->where('user_id', $user->id)
                    ->where('is_active', true)
            )
            ->orderBy('name')
            ->get();
    }

    /**
     * Platform-admin tenant directory: name, status, and creation metadata only.
     *
     * Does not load memberships, catalog, orders, conversations, or credentials.
     *
     * @return LengthAwarePaginator<int, Business>
     */
    public function paginateForAdminDirectory(?string $search = null, int $perPage = 20): LengthAwarePaginator
    {
        return Business::query()
            ->select(['id', 'name', 'is_active', 'created_at'])
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where('name', 'like', $term);
            })
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Activate a business account. Idempotent when already active.
     *
     * Only mutates is_active. Does not cascade to memberships, catalog, inventory,
     * orders, conversations, or the acting administrator's BusinessContext session.
     */
    public function activate(Business $business): Business
    {
        if ($business->is_active) {
            return $business;
        }

        $business->is_active = true;
        $business->save();

        return $business->refresh();
    }

    /**
     * Deactivate a business account. Idempotent when already inactive.
     *
     * Mutates is_active and cancels the tenant's queued automatic messages. Does not delete
     * the business or cascade status to related tenant records. Existing BusinessContext
     * checks reject inactive businesses; ChatbotAutomationGate and AiGateway stop its bot.
     */
    public function deactivate(Business $business): Business
    {
        if (! $business->is_active) {
            return $business;
        }

        return DB::transaction(function () use ($business): Business {
            $business->is_active = false;
            $business->save();
            $this->automationGate->cancelQueuedAutomaticMessages((int) $business->id);

            return $business->refresh();
        });
    }
}
