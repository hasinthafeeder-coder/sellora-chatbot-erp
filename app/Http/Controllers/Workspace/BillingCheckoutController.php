<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\StripeCatalogService;
use App\Domain\Billing\Services\StripeCheckoutService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Billing\Services\TenantCreditDashboardService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tenant Stripe Checkout entry points. Redirects never grant entitlements.
 */
class BillingCheckoutController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly StripeCatalogService $catalog,
        private readonly StripeCheckoutService $checkout,
        private readonly TenantCreditDashboardService $credits,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionPlanCatalog $plans,
    ) {}

    public function topUp(Request $request): View|RedirectResponse
    {
        $this->authorize(BusinessPermission::BillingManage->value);
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        if (! $this->catalog->creditTopUpAvailable()) {
            return redirect()
                ->route('billing.usage')
                ->with('error', 'AI credit top-up is not configured for this deployment yet.');
        }

        return view('billing.top-up', [
            'business' => $business,
            'packs' => $this->catalog->enabledCreditPacks(),
            'overview' => $this->credits->overview($business),
            'purchases' => BillingPaymentPurchase::query()
                ->where('business_id', $business->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
        ]);
    }

    public function startSubscription(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::BillingManage->value);
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        if (! $this->plans->gatewayCheckoutAvailable()) {
            return redirect()->route('subscription-enquiries.create', [
                'plan' => $this->catalog->subscriptionPlan()['plan_code'],
            ]);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->billingOwners->assertUserOwnsBusinessBilling($user, $business);
            $result = $this->checkout->beginSubscriptionCheckout($business, $user);
        } catch (AccessDeniedHttpException $e) {
            return redirect()
                ->route('billing.usage')
                ->with('error', $e->getMessage());
        } catch (BillingException $e) {
            return redirect()
                ->route('billing.usage')
                ->with('error', $e->getMessage());
        }

        return redirect()->away($result['checkout_url']);
    }

    public function startTopUp(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::BillingManage->value);
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $packageCode = trim((string) $request->input('package_code', ''));
        /** @var User $user */
        $user = $request->user();

        try {
            $this->billingOwners->assertUserOwnsBusinessBilling($user, $business);
            $result = $this->checkout->beginCreditTopUpCheckout($business, $user, $packageCode);
        } catch (AccessDeniedHttpException $e) {
            return redirect()
                ->route('billing.top-up')
                ->with('error', $e->getMessage());
        } catch (InvalidArgumentException|BillingException $e) {
            return redirect()
                ->route('billing.top-up')
                ->with('error', $e->getMessage());
        }

        return redirect()->away($result['checkout_url']);
    }

    public function success(Request $request): View
    {
        $this->authorize(BusinessPermission::BillingManage->value);
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $sessionId = trim((string) $request->query('session_id', ''));
        $purchase = null;
        if ($sessionId !== '') {
            $purchase = BillingPaymentPurchase::query()
                ->where('business_id', $business->id)
                ->where('stripe_checkout_session_id', $sessionId)
                ->first();
        }

        return view('billing.checkout-result', [
            'business' => $business,
            'outcome' => 'success_redirect',
            'title' => 'Payment submitted',
            'message' => 'Stripe Checkout completed in the browser. BizBot activates paid entitlements only after a verified Stripe webhook — this page does not grant credits or subscription access by itself.',
            'purchase' => $purchase,
            'overview' => $this->credits->overview($business),
        ]);
    }

    public function cancel(Request $request): View
    {
        $this->authorize(BusinessPermission::BillingManage->value);
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $purchaseId = (int) $request->query('purchase', 0);
        $purchase = null;
        if ($purchaseId > 0) {
            $purchase = BillingPaymentPurchase::query()
                ->where('business_id', $business->id)
                ->whereKey($purchaseId)
                ->first();

            if ($purchase !== null
                && in_array($purchase->status, [BillingPaymentStatus::Pending, BillingPaymentStatus::CheckoutCreated], true)
            ) {
                $purchase->status = BillingPaymentStatus::Cancelled;
                $purchase->cancelled_at = now()->utc();
                $purchase->save();
            }
        }

        return view('billing.checkout-result', [
            'business' => $business,
            'outcome' => 'cancelled',
            'title' => 'Checkout cancelled',
            'message' => 'No payment was completed. Your credit balance and subscription were not changed by this redirect.',
            'purchase' => $purchase,
            'overview' => $this->credits->overview($business),
        ]);
    }
}
