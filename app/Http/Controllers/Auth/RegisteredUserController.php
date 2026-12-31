<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Billing\Services\BillingIntentService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use App\Support\Brand;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Self-serve tenant signup (production SaaS onboarding foundation).
 *
 * Creates a normal user only — never grants platform admin. Business membership
 * is created separately via authenticated CreateBusiness (Task 19A).
 * Selected billing intents are session hints only — never grant paid entitlements.
 */
class RegisteredUserController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly SecurityAuditLogger $securityAudit,
        private readonly BillingIntentService $billingIntent,
    ) {}

    public function create(Request $request): View
    {
        $this->billingIntent->captureFromRequest($request);

        return view('pages.register', [
            'billingIntent' => $this->billingIntent->current($request),
            'brandName' => Brand::productName(),
            'invitedEmail' => $request->session()->get(TeamInvitationController::SESSION_KEY.'.email'),
        ]);
    }

    public function store(RegisterRequest $request): RedirectResponse
    {
        $this->billingIntent->captureFromRequest($request);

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
            'billing_intent' => $this->billingIntent->current($request),
        ], request: $request);

        // Invited people join an existing business instead of creating one.
        $invitationUrl = $request->session()->pull(TeamInvitationController::SESSION_KEY.'.url');
        if (is_string($invitationUrl)) {
            $request->session()->forget([TeamInvitationController::SESSION_KEY, 'url.intended']);

            return redirect()->to($invitationUrl);
        }

        $message = 'Account created. Create a business to enter your workspace.';
        if ($this->billingIntent->current($request) === BillingIntentService::INTENT_SUBSCRIBE) {
            $message = 'Account created. Create your business, then send a plan enquiry from AI credits & usage — our team activates subscriptions after verifying your bank transfer.';
        }

        return redirect()->route('businesses.create')
            ->with('success', $message);
    }
}
