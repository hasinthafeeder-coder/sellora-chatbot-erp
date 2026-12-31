<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\PayHere\PayHereConfig;
use App\Domain\Billing\PayHere\PayHereSubscriptionService;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\StripeCatalogService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Billing\Services\SubscriptionStatusService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\StartPayHereSubscriptionRequest;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tenant entry points for PayHere recurring billing.
 *
 * Browser return/cancel redirects are untrusted and never activate or extend
 * a subscription; only verified PayHere notifications do.
 */
class PayHereSubscriptionController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly PayHereSubscriptionService $payHere,
        private readonly SubscriptionPlanCatalog $plans,
        private readonly StripeCatalogService $planPresentation,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionStatusService $status,
        private readonly PayHereConfig $config,
    ) {}

    public function create(Request $request): View|RedirectResponse
    {
        $business = $this->business();

        if (! $this->plans->payHereRecurringAvailable()) {
            return redirect()->route('billing.usage')->with('error', 'Card subscriptions through PayHere are not available right now. You can request a bank-transfer subscription instead.');
        }

        /** @var User $user */
        $user = $request->user();
        if (! $this->billingOwners->userOwns($user, $this->billingOwners->resolveForBusiness($business))) {
            return redirect()->route('billing.usage')->with('error', 'Only the billing owner can start a subscription.');
        }

        $name = preg_split('/\s+/', trim((string) $user->name), 2) ?: [];

        return view('billing.payhere-subscribe', [
            'business' => $business,
            'plan' => $this->planPresentation->subscriptionPlan(),
            'subscriptionStatus' => $this->status->forBusiness($business),
            'sandbox' => $this->config->sandbox(),
            'prefill' => [
                'first_name' => $name[0] ?? '',
                'last_name' => $name[1] ?? '',
            ],
        ]);
    }

    public function start(StartPayHereSubscriptionRequest $request): Response|RedirectResponse
    {
        $business = $this->business();
        /** @var User $user */
        $user = $request->user();

        try {
            $checkout = $this->payHere->beginRecurringAuthorization($business, $user, $request->safe()->only([
                'first_name', 'last_name', 'phone', 'address', 'city',
            ]));
        } catch (AccessDeniedHttpException|BillingException $e) {
            return redirect()->route('billing.usage')->with('error', $e->getMessage());
        }

        return response()
            ->view('billing.payhere-redirect', [
                'actionUrl' => $checkout['action_url'],
                'fields' => $checkout['fields'],
                'sandbox' => $this->config->sandbox(),
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function returned(Request $request): View
    {
        $business = $this->business();
        $agreement = $this->payHere->findForBusiness($business, (string) $request->query('order', ''));

        return view('billing.payhere-result', [
            'business' => $business,
            'outcome' => 'returned',
            'title' => 'Payment submitted to PayHere',
            'message' => 'Thank you. Your subscription activates only after PayHere sends Sellora a verified payment confirmation — this page does not activate anything by itself. This usually takes a few moments; refresh the billing page to see the latest status.',
            'agreement' => $agreement,
            'subscriptionStatus' => $this->status->forBusiness($business),
        ]);
    }

    public function cancel(Request $request): View
    {
        $business = $this->business();
        $agreement = $this->payHere->markAbandonedFromBrowser($business, (string) $request->query('order', ''));

        return view('billing.payhere-result', [
            'business' => $business,
            'outcome' => 'cancelled',
            'title' => 'Card authorization cancelled',
            'message' => 'No subscription was started. If PayHere nevertheless confirms a payment, it will be applied and our team will review it.',
            'agreement' => $agreement,
            'subscriptionStatus' => $this->status->forBusiness($business),
        ]);
    }

    public function cancelAutoRenewal(Request $request): RedirectResponse
    {
        $business = $this->business();
        $request->validate([
            'confirm_cancel_auto_renewal' => ['accepted'],
        ], [
            'confirm_cancel_auto_renewal.accepted' => 'Confirm that you want to stop automatic renewal.',
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $agreement = $this->payHere->requestCancellation($business, $user);
        } catch (AccessDeniedHttpException|BillingException $e) {
            return redirect()->route('billing.usage')->with('error', $e->getMessage());
        }

        return redirect()->route('billing.usage')->with(
            'success',
            $agreement->cancelled_at !== null
                ? 'Automatic renewal was cancelled. Your access continues until the end of the paid period.'
                : 'Your cancellation request was recorded. Our team will confirm the cancellation with PayHere; your access continues until the end of the paid period.'
        );
    }

    private function business(): Business
    {
        $this->authorize(BusinessPermission::BillingManage->value);
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        return $business;
    }
}
