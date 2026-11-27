<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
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
    ) {}

    public function __invoke(SwitchBusinessRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $previousBusinessId = $request->session()->get(BusinessContext::SESSION_KEY);
        $targetBusinessId = (int) $request->validated('business_id');

        try {
            $this->businessContext->activate($user, $targetBusinessId, $request);
        } catch (AccessDeniedHttpException) {
            // Preserve any previously valid active business already in the session.
            if ($previousBusinessId !== null && $previousBusinessId !== '') {
                $request->session()->put(BusinessContext::SESSION_KEY, $previousBusinessId);
            }

            throw ValidationException::withMessages([
                'business_id' => 'Unable to switch business.',
            ]);
        }

        return redirect()->route('dashboard');
    }
}
