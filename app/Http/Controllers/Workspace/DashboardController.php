<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Models\BusinessMembership;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
    ) {}

    public function __invoke(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $membershipCount = BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('business', fn ($query) => $query->where('is_active', true))
            ->count();

        if ($membershipCount > 0) {
            $this->ensureBusinessContext($user, $request);
        }

        return view('dashboard.index', [
            'hasBusinessMembership' => $membershipCount > 0,
        ]);
    }

    /**
     * If the session has no verified business yet, activate the user's first
     * active membership. Client-supplied IDs are never trusted here.
     */
    private function ensureBusinessContext(User $user, Request $request): void
    {
        $sessionId = $request->session()->get(BusinessContext::SESSION_KEY);

        if ($sessionId !== null && $sessionId !== '') {
            try {
                $this->businessContext->activate($user, $sessionId, $request);

                return;
            } catch (\Throwable) {
                $request->session()->forget(BusinessContext::SESSION_KEY);
            }
        }

        $membership = BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('business', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->first();

        if ($membership === null) {
            return;
        }

        $this->businessContext->activate($user, $membership->business_id, $request);
    }
}
