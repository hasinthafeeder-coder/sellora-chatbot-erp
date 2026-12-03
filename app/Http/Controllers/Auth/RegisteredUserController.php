<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Self-serve tenant signup (production SaaS onboarding foundation).
 *
 * Creates a normal user only — never grants platform admin. Business membership
 * is created separately via authenticated CreateBusiness (Task 19A).
 */
class RegisteredUserController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function create(): View
    {
        return view('pages.register');
    }

    public function store(RegisterRequest $request): RedirectResponse
    {
        $user = User::query()->create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
            'is_platform_admin' => false,
        ]);

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(
            AuthenticatedSessionController::PORTAL_SESSION_KEY,
            AuthenticatedSessionController::PORTAL_WORKSPACE
        );
        $request->session()->forget(BusinessContext::SESSION_KEY);
        $this->businessContext->clear();

        $this->securityAudit->record('auth.registered', $user, metadata: [
            'portal' => AuthenticatedSessionController::PORTAL_WORKSPACE,
        ], request: $request);

        return redirect()->route('dashboard')
            ->with('success', 'Account created. Create a business to enter your workspace.');
    }
}
