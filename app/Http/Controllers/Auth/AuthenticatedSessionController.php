<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\Users\Models\BusinessMembership;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public const PORTAL_SESSION_KEY = 'auth.portal';

    public const PORTAL_WORKSPACE = 'workspace';

    public const PORTAL_ADMIN = 'admin';

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function create(): View
    {
        return view('pages.sign-in');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();
        $request->session()->put(self::PORTAL_SESSION_KEY, self::PORTAL_WORKSPACE);

        /** @var User $user */
        $user = $request->user();

        $this->establishBusinessContextIfPossible($user, $request);

        $this->securityAudit->record('auth.login_workspace', $user, metadata: [
            'portal' => self::PORTAL_WORKSPACE,
        ], request: $request);

        return redirect()->intended(route('dashboard'));
    }

    public function createAdmin(): View
    {
        return view('pages.admin-sign-in');
    }

    public function storeAdmin(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        /** @var User $user */
        $user = $request->user();

        if (! $user->isPlatformAdmin()) {
            Auth::guard('web')->logout();
            $request->session()->forget(BusinessContext::SESSION_KEY);
            $this->businessContext->clear();
            $request->session()->regenerate();

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $request->session()->regenerate();
        $request->session()->put(self::PORTAL_SESSION_KEY, self::PORTAL_ADMIN);
        $request->session()->forget(BusinessContext::SESSION_KEY);
        $this->businessContext->clear();

        $this->securityAudit->record('auth.login_admin', $user, metadata: [
            'portal' => self::PORTAL_ADMIN,
        ], request: $request);

        return redirect()->intended(route('admin.landing'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $portal = $request->session()->get(self::PORTAL_SESSION_KEY);

        /** @var User|null $user */
        $user = $request->user();

        $this->securityAudit->record('auth.logout', $user, metadata: [
            'portal' => is_string($portal) ? $portal : null,
        ], request: $request);

        Auth::guard('web')->logout();

        $this->businessContext->clear();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route(
            $portal === self::PORTAL_ADMIN ? 'admin.sign-in' : 'sign-in'
        );
    }

    /**
     * Activate a verified membership business in session when the user has one.
     * Never invents or assigns a business for users without membership.
     */
    private function establishBusinessContextIfPossible(User $user, Request $request): void
    {
        $membership = BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('business', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->first();

        if ($membership === null) {
            $request->session()->forget(BusinessContext::SESSION_KEY);

            return;
        }

        $this->businessContext->activate($user, $membership->business_id, $request);
    }
}
