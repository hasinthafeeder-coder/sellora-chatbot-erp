<?php

namespace App\Http\Controllers\Marketing;

use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\StoreSubscriptionEnquiryRequest;
use App\Models\User;
use App\Support\Brand;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Public "enquire about this plan" flow. No payment gateway, no entitlements.
 *
 * Guests and signed-in users may enquire. For signed-in users the business is
 * taken only from a membership-verified BusinessContext, never from the form.
 */
class SubscriptionEnquiryController extends Controller
{
    public const SESSION_REFERENCE_KEY = 'subscription_enquiry_reference';

    public function __construct(
        private readonly SubscriptionPlanCatalog $plans,
        private readonly SubscriptionEnquiryService $enquiries,
        private readonly BusinessContext $businessContext,
    ) {}

    public function create(Request $request): View
    {
        $offered = $this->plans->offeredPlans();
        $requested = trim((string) $request->query('plan', ''));
        $selected = $this->plans->find($requested) ?? $offered[0];

        /** @var User|null $user */
        $user = $request->user();
        $business = $this->resolveBusiness($request);

        return view('marketing.enquire', [
            'plans' => $offered,
            'selectedPlanCode' => old('plan_code', $selected['plan_code']),
            'invalidPlanRequested' => $requested !== '' && $this->plans->find($requested) === null,
            'prefill' => [
                'full_name' => $user?->name,
                'email' => $user?->email,
                'business_name' => $business?->name,
            ],
            'brandName' => Brand::productName(),
            'contactEmail' => Brand::contactEmail(),
        ]);
    }

    public function store(StoreSubscriptionEnquiryRequest $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        try {
            $result = $this->enquiries->submit(
                $request->safe()->only([
                    'plan_code',
                    'full_name',
                    'business_name',
                    'email',
                    'contact_number',
                    'estimated_requirements',
                    'message',
                ]),
                $user,
                $this->resolveBusiness($request),
            );
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['plan_code' => $e->getMessage()]);
        }

        return redirect()
            ->route('subscription-enquiries.thanks')
            ->with(self::SESSION_REFERENCE_KEY, $result['enquiry']->reference)
            ->with('subscription_enquiry_duplicate', $result['duplicate']);
    }

    public function thanks(Request $request): View|RedirectResponse
    {
        $reference = $request->session()->get(self::SESSION_REFERENCE_KEY);
        if (! is_string($reference) || $reference === '') {
            return redirect()->route('subscription-enquiries.create');
        }

        return view('marketing.enquire-thanks', [
            'reference' => $reference,
            'duplicate' => (bool) $request->session()->get('subscription_enquiry_duplicate', false),
            'brandName' => Brand::productName(),
            'contactEmail' => Brand::contactEmail(),
        ]);
    }

    private function resolveBusiness(Request $request): ?Business
    {
        if ($request->user() === null) {
            return null;
        }

        try {
            return $this->businessContext->resolveFromRequest($request);
        } catch (HttpExceptionInterface) {
            return null;
        }
    }
}
