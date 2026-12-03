<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\SwitchBusinessRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Authenticated business-context switch.
 *
 * Membership and active-business checks are enforced by BusinessContext::activate().
 * Platform-admin flags and membership role labels never bypass those checks.
 */
class SwitchBusinessController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function __invoke(SwitchBusinessRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $previousBusinessId = $request->session()->get(BusinessContext::SESSION_KEY);
        $targetBusinessId = (int) $request->validated('business_id');

        try {
            $business = $this->businessContext->activate($user, $targetBusinessId, $request);
        } catch (AccessDeniedHttpException) {
            // Preserve any previously valid active business already in the session.
            if ($previousBusinessId !== null && $previousBusinessId !== '') {
                $request->session()->put(BusinessContext::SESSION_KEY, $previousBusinessId);
            }

            $this->securityAudit->record('business.switch_denied', $user, metadata: [
                'target_business_id' => $targetBusinessId,
            ], request: $request);

            throw ValidationException::withMessages([
                'business_id' => 'Unable to switch business.',
            ]);
        }

        $this->securityAudit->record('business.switched', $user, $business, [
            'previous_business_id' => $previousBusinessId,
        ], $request);

        return redirect()->route('dashboard');
    }
}
