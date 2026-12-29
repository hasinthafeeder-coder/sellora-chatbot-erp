<?php

namespace App\Http\View\Composers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;
use Throwable;

/**
 * Shares presentation-only workspace context with Blade layouts.
 * Never treats client-supplied business IDs as authorization.
 */
class WorkspaceComposer
{
    public function __construct(
        private BusinessContext $businessContext,
        private BusinessService $businesses,
        private ModuleEntitlementService $entitlements,
    ) {}

    public function compose(View $view): void
    {
        $user = auth()->user();
        $business = $this->resolveDisplayBusiness($user);
        $eligible = $this->eligibleBusinesses($user);

        $view->with([
            'workspaceUser' => $user,
            'workspaceBusiness' => $business,
            'workspaceBusinessId' => $business?->getKey(),
            'workspaceEligibleBusinesses' => $eligible,
            'workspaceModules' => $business !== null ? $this->enabledModules($business) : null,
        ]);
    }

    /**
     * @return list<string>
     */
    private function enabledModules(Business $business): array
    {
        return array_keys(array_filter($this->entitlements->forBusiness($business)));
    }

    private function resolveDisplayBusiness(?Authenticatable $user): ?Business
    {
        if ($this->businessContext->check()) {
            return $this->businessContext->business();
        }

        if ($user === null) {
            return null;
        }

        $sessionId = session(BusinessContext::SESSION_KEY);

        if ($sessionId === null || $sessionId === '') {
            return null;
        }

        try {
            return $this->businessContext->resolve($user, $sessionId);
        } catch (Throwable) {
            // Soft display only — missing/invalid context must not break the shell.
            return null;
        }
    }

    /**
     * @return Collection<int, Business>
     */
    private function eligibleBusinesses(?Authenticatable $user): Collection
    {
        if (! $user instanceof User) {
            return new Collection;
        }

        return $this->businesses->activeBusinessesForUser($user);
    }
}
