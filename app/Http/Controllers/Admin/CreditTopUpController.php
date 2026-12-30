<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\AdminCreditTopUpService;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Businesses\Models\Business;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCreditTopUpRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Platform-admin form for adding paid AI credits to one business.
 * Authorization: platform.admin middleware (route group) and the form request.
 */
class CreditTopUpController extends Controller
{
    public function __construct(
        private readonly AdminCreditTopUpService $topUps,
        private readonly CreditAccountService $credits,
        private readonly BillingOwnerService $billingOwners,
    ) {}

    public function create(Business $business): View
    {
        try {
            $balance = $this->credits->balance($business);
            $sharedWith = $this->billingOwners
                ->businessesForOwner($this->billingOwners->resolveForBusiness($business))
                ->reject(fn (Business $other): bool => $other->is($business))
                ->pluck('name')
                ->all();
        } catch (InvalidArgumentException) {
            $balance = null; // No member yet, so no billing owner.
            $sharedWith = [];
        }

        return view('admin.businesses.credits', [
            'business' => $business,
            'balance' => $balance,
            'sharedWith' => $sharedWith,
            'topUps' => $this->topUps->recentFor($business),
        ]);
    }

    public function store(StoreCreditTopUpRequest $request, Business $business): RedirectResponse
    {
        try {
            $allocation = $this->topUps->topUp(
                business: $business,
                amount: (string) $request->validated('amount'),
                paymentReference: (string) $request->validated('payment_reference'),
                admin: $request->user(),
                note: $request->validated('note'),
            );
        } catch (BillingException $e) {
            return back()->withInput()->withErrors(['top_up' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.businesses.credits.create', $business)
            ->with('success', 'LKR '.$allocation->original_amount.' credits added.');
    }
}
