<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Actions\CreateBusiness;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\StoreBusinessRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Authenticated tenant business creation (Task 19A).
 *
 * Uses CreateBusiness → createWithMembership, then BusinessContext::activate.
 * Does not grant platform-admin privileges or invent membership roles.
 */
class BusinessController extends Controller
{
    private const CREATOR_ROLE = 'member';

    public function __construct(
        private readonly CreateBusiness $createBusiness,
        private readonly BusinessContext $businessContext,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function create(): View
    {
        return view('businesses.create');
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
        ], $request);

        return redirect()
            ->route('dashboard')
            ->with('success', 'Business created.');
    }
}
