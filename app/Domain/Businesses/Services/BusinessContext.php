<?php

namespace App\Domain\Businesses\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Users\Enums\BusinessPermission;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class BusinessContext
{
    public const SESSION_KEY = 'active_business_id';

    public const HEADER_NAME = 'X-Business-Id';

    private ?Business $business = null;

    private ?BusinessMembership $membership = null;

    public function __construct(
        private BusinessService $businesses,
    ) {}

    /**
     * Resolve and bind the active business for an authenticated user.
     *
     * A client-supplied business id is only a selection hint — membership is
     * always verified server-side before the context is established.
     */
    public function resolve(User $user, int|string $businessId): Business
    {
        $business = Business::query()->whereKey($businessId)->first();

        if ($business === null || ! $business->is_active) {
            $this->clear();

            throw new AccessDeniedHttpException('Unable to resolve an active business context.');
        }

        $membership = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ($membership === null) {
            $this->clear();

            throw new AccessDeniedHttpException('Unable to resolve an active business context.');
        }

        $this->business = $business;
        $this->membership = $membership;

        return $business;
    }

    /**
     * Resolve from the current request (header → input → session), verifying membership.
     */
    public function resolveFromRequest(Request $request): Business
    {
        $user = $request->user();

        if ($user === null) {
            $this->clear();

            throw new UnauthorizedHttpException('', 'Authentication is required to establish business context.');
        }

        $businessId = $this->extractBusinessId($request);

        if ($businessId === null) {
            $businessId = $this->sessionBusinessId($request, $user)
                ?? $this->firstActiveMembershipBusinessId($user);
        }

        if ($businessId === null) {
            $this->clear();

            throw new AccessDeniedHttpException('Business context is required.');
        }

        $business = $this->resolve($user, $businessId);

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $business->id);
        }

        return $business;
    }

    /**
     * Verify membership and persist the selection in the session when available.
     */
    public function activate(User $user, int|string $businessId, ?Request $request = null): Business
    {
        $business = $this->resolve($user, $businessId);

        $request ??= request();

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $business->id);
        }

        return $business;
    }

    public function business(): ?Business
    {
        return $this->business;
    }

    public function membership(): ?BusinessMembership
    {
        return $this->membership;
    }

    public function check(): bool
    {
        return $this->business !== null && $this->membership !== null;
    }

    public function clear(): void
    {
        $this->business = null;
        $this->membership = null;
    }

    public function userCanAccess(User $user, Business $business): bool
    {
        return $business->is_active
            && $this->businesses->userHasActiveMembership($user, $business);
    }

    /**
     * Whether the user's role in the active business holds a permission. False without
     * an active context, for another user's context and for unknown role values.
     */
    public function allows(User $user, BusinessPermission $permission): bool
    {
        if ($this->business === null || $this->membership === null) {
            return false;
        }

        return (int) $this->membership->user_id === (int) $user->id
            && $this->userCanAccess($user, $this->business)
            && ($this->membership->businessRole()?->allows($permission) ?? false);
    }

    /**
     * The business remembered in the session. After the user is removed from its team,
     * reading pages moves on to their next business. Writes keep the stale id and are
     * refused, so a form opened for one business is never saved into another. An id the
     * user never belonged to is also kept, and refused by resolve().
     */
    private function sessionBusinessId(Request $request, User $user): int|string|null
    {
        if (! $request->hasSession()) {
            return null;
        }

        $sessionId = $request->session()->get(self::SESSION_KEY);

        if ($sessionId === null || $sessionId === '') {
            return null;
        }

        if (! $request->isMethodSafe()) {
            return $sessionId;
        }

        $wasRemoved = BusinessMembership::query()
            ->where('business_id', $sessionId)
            ->where('user_id', $user->id)
            ->where('is_active', false)
            ->exists();

        return $wasRemoved ? null : $sessionId;
    }

    /**
     * Server-side fallback when no selection hint is present: the user's earliest
     * active membership for an active business. Never invents membership.
     */
    private function firstActiveMembershipBusinessId(User $user): ?int
    {
        $membership = BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('business', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->first();

        return $membership?->business_id;
    }

    private function extractBusinessId(Request $request): int|string|null
    {
        $header = $request->header(self::HEADER_NAME);

        if ($header !== null && $header !== '') {
            return $header;
        }

        $routeBusiness = $request->route('business');

        if ($routeBusiness instanceof Business) {
            return $routeBusiness->getKey();
        }

        if (is_numeric($routeBusiness)) {
            return $routeBusiness;
        }

        $input = $request->input('business_id');

        if ($input !== null && $input !== '') {
            return $input;
        }

        return null;
    }
}
