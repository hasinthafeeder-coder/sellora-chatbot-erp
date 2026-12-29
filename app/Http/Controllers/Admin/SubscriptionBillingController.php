<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Jobs\DeliverBillingNotification;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Models\PayHereNotification;
use App\Domain\Billing\PayHere\PayHereApiException;
use App\Domain\Billing\PayHere\PayHereConfig;
use App\Domain\Billing\PayHere\PayHereSubscriptionApi;
use App\Domain\Billing\PayHere\PayHereSubscriptionService;
use App\Domain\Billing\Services\BillingNotificationService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Billing\Services\SubscriptionPricing;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Platform-admin view of subscription renewals, PayHere agreements, held
 * notifications and billing notification delivery, with recovery actions.
 * Route group enforces auth + platform.admin; the domain service re-checks.
 */
class SubscriptionBillingController extends Controller
{
    public function __construct(
        private readonly PayHereSubscriptionService $payHere,
        private readonly PayHereConfig $config,
        private readonly PayHereSubscriptionApi $api,
        private readonly SubscriptionPricing $pricing,
        private readonly SubscriptionPlanCatalog $plans,
        private readonly BillingNotificationService $notifications,
    ) {}

    public function index(): View
    {
        $now = now()->utc();

        return view('admin.billing.subscriptions.index', [
            'configuration' => [
                'acquisition_mode' => $this->plans->acquisitionMode(),
                'payhere_enabled' => $this->config->enabled(),
                'payhere_environment' => $this->config->environment(),
                'payhere_blocker' => $this->config->initiationBlocker(),
                'payhere_offered' => $this->plans->payHereRecurringAvailable(),
                'payhere_api_configured' => $this->api->configured(),
                'pricing_error' => $this->pricing->configurationError(),
                'email_enabled' => $this->notifications->emailEnabled(),
            ],
            'actionRequired' => PayHereAgreement::query()
                ->with('business:id,name')
                ->where('requires_admin_action', true)
                ->orderByDesc('updated_at')
                ->limit(50)
                ->get(),
            'heldNotifications' => PayHereNotification::query()
                ->with('business:id,name')
                ->whereIn('outcome', [
                    PayHereNotification::OUTCOME_HELD,
                    PayHereNotification::OUTCOME_DEFERRED,
                    PayHereNotification::OUTCOME_REJECTED,
                ])
                ->where('received_at', '>=', $now->copy()->subDays(90))
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
            'expiring' => BillingSubscription::query()
                ->with('business:id,name')
                ->whereIn('status', [BillingSubscriptionStatus::Active, BillingSubscriptionStatus::Cancelled])
                ->whereBetween('current_period_ends_at', [$now->copy()->subDays(7), $now->copy()->addDays(14)])
                ->orderBy('current_period_ends_at')
                ->limit(100)
                ->get()
                ->unique('billing_owner_id'),
            'agreements' => PayHereAgreement::query()
                ->with('business:id,name')
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
            'notificationFailures' => BillingNotification::query()
                ->whereIn('status', [BillingNotification::STATUS_FAILED, BillingNotification::STATUS_NOT_SENT])
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ]);
    }

    public function showAgreement(PayHereAgreement $agreement): View
    {
        $agreement->load(['business:id,name,is_active', 'initiatedBy:id,name,email', 'latestSubscription']);

        return view('admin.billing.subscriptions.show', [
            'agreement' => $agreement,
            'notifications' => $agreement->notifications()->orderByDesc('id')->limit(100)->get(),
            'periods' => BillingSubscription::query()
                ->where('billing_owner_id', $agreement->billing_owner_id)
                ->orderByDesc('current_period_ends_at')
                ->limit(24)
                ->get(),
            'billingNotifications' => BillingNotification::query()
                ->where('billing_owner_id', $agreement->billing_owner_id)
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
            'apiConfigured' => $this->api->configured(),
        ]);
    }

    public function cancelViaApi(PayHereAgreement $agreement): RedirectResponse
    {
        return $this->attempt($agreement, fn (User $admin) => $this->payHere->cancelViaApi($agreement, $admin), 'Subscription cancelled through the PayHere API.');
    }

    public function markCancelled(Request $request, PayHereAgreement $agreement): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:500'],
            'confirm_cancelled_in_payhere' => ['accepted'],
        ]);

        return $this->attempt($agreement, fn (User $admin) => $this->payHere->markCancelledManually($agreement, $admin, $validated['note']), 'Agreement marked cancelled.');
    }

    public function retry(PayHereAgreement $agreement): RedirectResponse
    {
        /** @var User $admin */
        $admin = request()->user();

        try {
            $result = $this->payHere->retryViaApi($agreement, $admin);
        } catch (BillingException|PayHereApiException|InvalidArgumentException $e) {
            return $this->back($agreement)->withErrors(['agreement' => $e->getMessage()]);
        }

        return $result['ok']
            ? $this->back($agreement)->with('success', 'PayHere accepted the retry request. The subscription extends only when the verified payment notification arrives.')
            : $this->back($agreement)->withErrors(['agreement' => 'PayHere rejected the retry: '.$result['message']]);
    }

    public function clearFlag(Request $request, PayHereAgreement $agreement): RedirectResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return $this->attempt($agreement, fn (User $admin) => $this->payHere->clearAdminFlag($agreement, $admin, $validated['note']), 'Admin flag cleared.');
    }

    public function approveNotification(Request $request, PayHereNotification $notification): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:500'],
            'confirm_payment_in_payhere' => ['accepted'],
        ]);

        return $this->attemptNotification($notification, fn (User $admin) => $this->payHere->approveHeldPayment($notification, $admin, $validated['note']), 'Held payment approved and applied.');
    }

    public function dismissNotification(Request $request, PayHereNotification $notification): RedirectResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return $this->attemptNotification($notification, fn (User $admin) => $this->payHere->dismissHeldPayment($notification, $admin, $validated['note']), 'Notification dismissed.');
    }

    public function resendNotification(BillingNotification $billingNotification): RedirectResponse
    {
        if (! in_array($billingNotification->status, [BillingNotification::STATUS_FAILED, BillingNotification::STATUS_NOT_SENT], true)) {
            return redirect()->route('admin.billing.subscriptions.index')->withErrors(['billing' => 'Only failed or unsent notifications can be retried.']);
        }

        if (! $this->notifications->emailEnabled()) {
            return redirect()->route('admin.billing.subscriptions.index')->withErrors(['billing' => 'Billing email is disabled (SELLORA_BILLING_EMAIL_ENABLED). Follow up manually.']);
        }

        DeliverBillingNotification::dispatch((int) $billingNotification->id);

        return redirect()->route('admin.billing.subscriptions.index')->with('success', 'Notification queued for another delivery attempt.');
    }

    /**
     * @param  callable(User): mixed  $action
     */
    private function attempt(PayHereAgreement $agreement, callable $action, string $success): RedirectResponse
    {
        /** @var User $admin */
        $admin = request()->user();

        try {
            $action($admin);
        } catch (BillingException|PayHereApiException|InvalidArgumentException $e) {
            return $this->back($agreement)->withErrors(['agreement' => $e->getMessage()]);
        }

        return $this->back($agreement)->with('success', $success);
    }

    /**
     * @param  callable(User): mixed  $action
     */
    private function attemptNotification(PayHereNotification $notification, callable $action, string $success): RedirectResponse
    {
        /** @var User $admin */
        $admin = request()->user();
        $target = $notification->agreement_id !== null
            ? redirect()->route('admin.billing.subscriptions.agreements.show', $notification->agreement_id)
            : redirect()->route('admin.billing.subscriptions.index');

        try {
            $action($admin);
        } catch (BillingException|InvalidArgumentException $e) {
            return $target->withErrors(['agreement' => $e->getMessage()]);
        }

        return $target->with('success', $success);
    }

    private function back(PayHereAgreement $agreement): RedirectResponse
    {
        return redirect()->route('admin.billing.subscriptions.agreements.show', $agreement);
    }
}
