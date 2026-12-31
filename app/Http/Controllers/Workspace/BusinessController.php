<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\Services\BillingIntentService;
use App\Domain\Businesses\Actions\CreateBusiness;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\Users\Enums\BusinessRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\StoreBusinessRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Authenticated tenant business creation (Task 19A).
 *
 * Uses CreateBusiness → createWithMembership, then BusinessContext::activate.
 * The creator becomes the owner. Does not grant platform-admin privileges.
 */
class BusinessController extends Controller
{
    private const CREATOR_ROLE = BusinessRole::Owner->value;

    public function __construct(
        private readonly CreateBusiness $createBusiness,
        private readonly BusinessContext $businessContext,
        private readonly SecurityAuditLogger $securityAudit,
        private readonly BillingIntentService $billingIntent,
    ) {}

    public function create(Request $request): View
    {
        return view('businesses.create', [
            'billingIntent' => $this->billingIntent->current($request),
        ]);
    }

    public function store(StoreBusinessRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $business = $this->createBusiness->handle($user, [
                'name' => $request->validated('name'),
            ], self::CREATOR_ROLE);
        } catch (UniqueConstraintViolationException) {
            return back()
                ->withInput()
                ->withErrors([
                    'name' => 'A business with a similar name already exists. Choose a different name.',
                ]);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        $this->businessContext->activate($user, $business->id, $request);

        $this->securityAudit->record('business.created', $user, $business, [
            'membership_role_label' => self::CREATOR_ROLE,
            'billing_intent' => $this->billingIntent->current($request),
        ], $request);

        $route = $this->billingIntent->redirectRouteAfterBusinessCreated($request);

        $message = 'Business created.';
        if ($route === 'billing.usage') {
            $message = 'Business created. Review AI credits and send a plan enquiry — our team activates subscriptions after verifying your bank transfer.';
        } elseif ($route === 'billing.top-up') {
            $message = 'Business created. Continue to AI credit top-up when packs are configured.';
        }

        return redirect()
            ->route($route)
            ->with('success', $message);
    }
}
