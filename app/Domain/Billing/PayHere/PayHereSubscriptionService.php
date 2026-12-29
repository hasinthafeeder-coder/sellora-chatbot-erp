<?php

namespace App\Domain\Billing\PayHere;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Models\PayHereNotification;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\StripeCatalogService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionNotifier;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Billing\Services\SubscriptionPricing;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Starts PayHere recurring authorizations and handles customer/admin actions.
 *
 * Nothing here activates or extends a subscription: only verified PayHere
 * notifications (PayHereNotificationProcessor) or an admin approving a held,
 * signature-verified payment can do that.
 */
class PayHereSubscriptionService
{
    public function __construct(
        private readonly PayHereConfig $config,
        private readonly PayHereSignature $signature,
        private readonly PayHereSubscriptionApi $api,
        private readonly SubscriptionPricing $pricing,
        private readonly SubscriptionPlanCatalog $plans,
        private readonly StripeCatalogService $planPresentation,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly SubscriptionNotifier $notifier,
        private readonly SecurityAuditLogger $audit,
    ) {}

    /**
     * Create a pending agreement and the signed PayHere form fields.
     *
     * @param  array{first_name: string, last_name: string, phone: string, address: string, city: string}  $customer
     * @return array{agreement: PayHereAgreement, action_url: string, fields: array<string, string>}
     */
    public function beginRecurringAuthorization(Business $business, User $actor, array $customer): array
    {
        if (! $this->plans->payHereRecurringAvailable()) {
            throw new BillingException(
                $this->config->initiationBlocker()
                    ?? $this->pricing->configurationError()
                    ?? 'PayHere recurring billing is not offered for this deployment.'
            );
        }

        if (! $business->is_active) {
            throw new BillingException('This business is inactive and cannot start a subscription.');
        }

        $owner = $this->billingOwners->assertUserOwnsBusinessBilling($actor, $business);

        $email = mb_strtolower(trim((string) $actor->email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new BillingException('Your account needs a valid email address before starting a card subscription.');
        }

        $amount = $this->pricing->amount();
        $currency = $this->pricing->currency();
        if ($currency !== $this->config->currency()) {
            throw new BillingException('Subscription currency does not match the PayHere currency configuration.');
        }

        $plan = $this->planPresentation->subscriptionPlan();

        $agreement = DB::transaction(function () use ($business, $actor, $owner, $amount, $currency): PayHereAgreement {
            $this->billingOwners->lockForUpdate($owner);
            $this->abandonStalePending($owner);

            $blocking = PayHereAgreement::query()
                ->where('billing_owner_id', $owner->id)
                ->whereIn('status', array_map(fn ($s) => $s->value, PayHereAgreementStatus::blocking()))
                ->orderByDesc('id')
                ->first();

            if ($blocking !== null) {
                throw new BillingException(
                    $blocking->status === PayHereAgreementStatus::PendingAuthorization
                        ? 'A PayHere authorization is already in progress. Wait for confirmation or try again after '.$this->config->pendingTtlMinutes().' minutes.'
                        : 'Automatic renewal through PayHere is already set up for this billing account.'
                );
            }

            for ($attempt = 0; $attempt < 5; $attempt++) {
                try {
                    return DB::transaction(fn () => PayHereAgreement::query()->create([
                        'order_id' => 'SLR'.strtoupper(Str::random(20)),
                        'business_id' => $business->id,
                        'billing_owner_id' => $owner->id,
                        'initiated_by_user_id' => $actor->id,
                        'plan_code' => $this->pricing->planCode(),
                        'amount' => $amount,
                        'currency' => $currency,
                        'recurrence' => $this->config->recurrence(),
                        'duration' => $this->config->duration(),
                        'environment' => $this->config->environment(),
                        'merchant_id' => $this->config->merchantId(),
                        'status' => PayHereAgreementStatus::PendingAuthorization,
                    ]));
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }

            throw new BillingException('Could not allocate a unique PayHere order id.');
        });

        $this->audit->record('billing.payhere.authorization_started', $actor, $business, [
            'agreement_id' => $agreement->id,
            'environment' => $agreement->environment,
            'plan_code' => $agreement->plan_code,
        ]);

        $fields = [
            'merchant_id' => $agreement->merchant_id,
            'return_url' => route('billing.payhere.return', ['order' => $agreement->order_id]),
            'cancel_url' => route('billing.payhere.cancel', ['order' => $agreement->order_id]),
            'notify_url' => $this->config->notifyUrl(),
            'first_name' => $this->clean($customer['first_name'], 50),
            'last_name' => $this->clean($customer['last_name'], 50),
            'email' => $email,
            'phone' => $this->clean($customer['phone'], 20),
            'address' => $this->clean($customer['address'], 100),
            'city' => $this->clean($customer['city'], 50),
            'country' => $this->config->country(),
            'order_id' => $agreement->order_id,
            'items' => $this->clean($plan['product_name'].' monthly subscription', 100),
            'currency' => $agreement->currency,
            'recurrence' => $agreement->recurrence,
            'duration' => $agreement->duration,
            'amount' => Money::of((string) $agreement->amount, 'Amount'),
            'hash' => $this->signature->requestHash(
                $agreement->merchant_id,
                $agreement->order_id,
                (string) $agreement->amount,
                $agreement->currency,
            ),
        ];

        return [
            'agreement' => $agreement,
            'action_url' => $this->config->checkoutUrl(),
            'fields' => $fields,
        ];
    }

    /**
     * Browser return: read-only lookup scoped to the current business.
     */
    public function findForBusiness(Business $business, string $orderId): ?PayHereAgreement
    {
        $orderId = trim($orderId);
        if ($orderId === '' || strlen($orderId) > 64) {
            return null;
        }

        return PayHereAgreement::query()
            ->where('business_id', $business->id)
            ->where('order_id', $orderId)
            ->first();
    }

    /**
     * Browser cancel redirect. Untrusted, so it can only mark a still-pending
     * attempt abandoned; a later verified success is still honoured.
     */
    public function markAbandonedFromBrowser(Business $business, string $orderId): ?PayHereAgreement
    {
        $agreement = $this->findForBusiness($business, $orderId);
        if ($agreement === null) {
            return null;
        }

        return DB::transaction(function () use ($agreement): PayHereAgreement {
            $locked = PayHereAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PayHereAgreementStatus::PendingAuthorization) {
                $locked->status = PayHereAgreementStatus::Abandoned;
                $locked->abandoned_at = now()->utc();
                $meta = $locked->metadata ?? [];
                $meta['abandoned_via'] = 'browser_cancel_url';
                $locked->metadata = $meta;
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * Latest agreement shown to the tenant (ignores attempts abandoned before authorization).
     */
    public function latestForOwnerOf(Business $business): ?PayHereAgreement
    {
        $owner = $this->billingOwners->resolveForBusiness($business);

        return PayHereAgreement::query()
            ->where('billing_owner_id', $owner->id)
            ->where('status', '!=', PayHereAgreementStatus::Abandoned->value)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Billing owner asks to stop automatic renewal. Uses the documented
     * Subscription Manager cancel API when configured; otherwise records the
     * request for an admin to cancel in the PayHere portal. Access always
     * continues through the paid period.
     */
    public function requestCancellation(Business $business, User $actor): PayHereAgreement
    {
        $owner = $this->billingOwners->assertUserOwnsBusinessBilling($actor, $business);

        $agreement = PayHereAgreement::query()
            ->where('billing_owner_id', $owner->id)
            ->whereIn('status', [PayHereAgreementStatus::Active->value, PayHereAgreementStatus::PaymentFailed->value])
            ->orderByDesc('id')
            ->first();

        if ($agreement === null) {
            throw new BillingException('There is no active PayHere automatic renewal to cancel.');
        }

        $agreement = DB::transaction(function () use ($agreement, $actor): PayHereAgreement {
            $locked = PayHereAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [PayHereAgreementStatus::Active, PayHereAgreementStatus::PaymentFailed], true)) {
                return $locked;
            }

            $locked->status = PayHereAgreementStatus::CancelRequested;
            $locked->cancellation_requested_at = now()->utc();
            $locked->cancellation_requested_by_user_id = $actor->id;
            $locked->save();

            return $locked;
        });

        $this->audit->record('billing.payhere.cancellation_requested', $actor, $business, [
            'agreement_id' => $agreement->id,
        ]);

        if ($agreement->status !== PayHereAgreementStatus::CancelRequested) {
            return $agreement;
        }

        if ($this->api->configured() && $agreement->payhere_subscription_id !== null) {
            try {
                return $this->cancelViaApi($agreement, null);
            } catch (BillingException|PayHereApiException) {
                // Fall through to the manual path; the request stays recorded.
            }
        }

        DB::transaction(function () use ($agreement): void {
            $locked = PayHereAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            $locked->flagForAdmin('Customer requested cancellation — cancel in PayHere portal and mark cancelled.');
            $locked->save();
        });

        $this->notifier->payHereCancellationRequested($agreement->refresh());

        return $agreement->refresh();
    }

    /**
     * Cancel via the PayHere Subscription Manager API (admin or customer-triggered).
     */
    public function cancelViaApi(PayHereAgreement $agreement, ?User $admin): PayHereAgreement
    {
        if ($admin !== null) {
            $this->assertAdmin($admin);
        }

        if (! $this->api->configured()) {
            throw new BillingException('The PayHere Subscription Manager API is not configured. Cancel in the PayHere portal, then mark the agreement cancelled.');
        }

        if ($agreement->payhere_subscription_id === null) {
            throw new BillingException('PayHere has not reported a subscription id for this agreement yet.');
        }

        $result = $this->api->cancel((string) $agreement->payhere_subscription_id);
        $alreadyCancelled = str_contains(strtolower($result['message']), 'already cancelled');

        if (! $result['ok'] && ! $alreadyCancelled) {
            throw new BillingException('PayHere did not cancel the subscription: '.$result['message']);
        }

        return $this->markCancelled($agreement, $admin, $alreadyCancelled ? 'payhere_api_already_cancelled' : 'payhere_api');
    }

    /**
     * Admin confirms the subscription was cancelled in the PayHere portal.
     */
    public function markCancelledManually(PayHereAgreement $agreement, User $admin, string $note): PayHereAgreement
    {
        $this->assertAdmin($admin);
        $note = $this->clean($note, 500);
        if ($note === '') {
            throw new BillingException('Add a note describing how the cancellation was confirmed in PayHere.');
        }

        return $this->markCancelled($agreement, $admin, 'manual_portal', $note);
    }

    /**
     * Ask PayHere to retry a failed subscription. Extension still happens only
     * when the resulting verified notification arrives.
     *
     * @return array{ok: bool, message: string}
     */
    public function retryViaApi(PayHereAgreement $agreement, User $admin): array
    {
        $this->assertAdmin($admin);

        if (! $this->api->configured()) {
            throw new BillingException('The PayHere Subscription Manager API is not configured.');
        }

        if ($agreement->payhere_subscription_id === null || $agreement->status !== PayHereAgreementStatus::PaymentFailed) {
            throw new BillingException('Only agreements with a failed renewal and a known PayHere subscription id can be retried.');
        }

        $result = $this->api->retry((string) $agreement->payhere_subscription_id);

        $this->audit->record('billing.payhere.retry_requested', $admin, $agreement->business, [
            'agreement_id' => $agreement->id,
            'accepted' => $result['ok'],
        ]);

        return $result;
    }

    /**
     * Apply a signature-verified payment that was held for review, after the
     * admin confirmed it in the PayHere merchant portal.
     */
    public function approveHeldPayment(PayHereNotification $notification, User $admin, string $note): PayHereNotification
    {
        $this->assertAdmin($admin);
        $note = $this->clean($note, 500);
        if ($note === '') {
            throw new BillingException('Add a note describing how the payment was confirmed in PayHere.');
        }

        return DB::transaction(function () use ($notification, $admin, $note): PayHereNotification {
            $locked = PayHereNotification::query()->whereKey($notification->id)->lockForUpdate()->firstOrFail();
            if ($locked->outcome !== PayHereNotification::OUTCOME_HELD) {
                throw new BillingException('Only payments held for review can be approved.');
            }

            if (! $locked->signature_verified || $locked->status_code !== 2 || $locked->payhere_payment_id === null) {
                throw new BillingException('Only signature-verified successful payments can be approved.');
            }

            if ($locked->kind === PayHereNotification::KIND_LIFECYCLE) {
                throw new BillingException('Lifecycle reports are not payments and cannot be approved.');
            }

            $agreement = PayHereAgreement::query()->whereKey($locked->agreement_id)->lockForUpdate()->firstOrFail();
            if (Money::compare((string) $locked->confirmed_amount, (string) $agreement->amount) !== 0
                || $locked->confirmed_currency !== $agreement->currency
            ) {
                throw new BillingException('The held payment amount or currency does not match the agreement and cannot be approved.');
            }

            $paymentId = (string) $locked->payhere_payment_id;
            $alreadyApplied = PayHereNotification::query()
                ->where('payhere_payment_id', $paymentId)
                ->whereKeyNot($locked->id)
                ->whereIn('outcome', [PayHereNotification::OUTCOME_APPLIED, PayHereNotification::OUTCOME_RESOLVED])
                ->exists()
                || BillingSubscription::query()->where('idempotency_key', 'payhere_payment:'.$paymentId)->exists();
            if ($alreadyApplied) {
                throw new BillingException('PayHere payment '.$paymentId.' is already applied to a subscription period and cannot be approved again.');
            }

            $business = Business::query()->findOrFail($agreement->business_id);
            if ((int) $this->billingOwners->resolveForBusiness($business)->id !== (int) $agreement->billing_owner_id) {
                throw new BillingException('The business billing owner no longer matches this PayHere agreement.');
            }
            $subscription = $this->subscriptions->activateNextPaidPeriod(
                business: $business,
                idempotencyKey: 'payhere_payment:'.$locked->payhere_payment_id,
                paidAmount: (string) $locked->confirmed_amount,
                paidCurrency: (string) $locked->confirmed_currency,
                paymentReference: 'payhere:'.$locked->payhere_payment_id,
                paymentMethod: 'payhere_recurring',
                actor: $admin,
                anchorGraceDays: $this->config->renewalAnchorGraceDays(),
                metadata: [
                    'payhere_order_id' => $agreement->order_id,
                    'payhere_payment_id' => $locked->payhere_payment_id,
                    'payhere_kind' => $locked->kind,
                    'approved_after_review' => true,
                ],
            );

            $locked->outcome = PayHereNotification::OUTCOME_RESOLVED;
            $locked->outcome_reason = mb_substr('Approved by admin: '.$note, 0, 255);
            $locked->billing_subscription_id = $subscription->id;
            $locked->processed_at = now()->utc();
            $locked->save();

            $agreement->latest_billing_subscription_id = $subscription->id;
            $agreement->last_payment_at = $agreement->last_payment_at ?? now()->utc();
            if (in_array($agreement->status, [PayHereAgreementStatus::PendingAuthorization, PayHereAgreementStatus::Abandoned, PayHereAgreementStatus::PaymentFailed], true)) {
                $agreement->status = PayHereAgreementStatus::Active;
                $agreement->authorized_at = $agreement->authorized_at ?? now()->utc();
            }
            $agreement->save();

            $this->audit->record('billing.payhere.held_payment_approved', $admin, $business, [
                'agreement_id' => $agreement->id,
                'notification_id' => $locked->id,
                'billing_subscription_id' => $subscription->id,
            ]);

            return $locked;
        });
    }

    public function dismissHeldPayment(PayHereNotification $notification, User $admin, string $note): PayHereNotification
    {
        $this->assertAdmin($admin);
        $note = $this->clean($note, 500);
        if ($note === '') {
            throw new BillingException('Add a note explaining why this notification is dismissed.');
        }

        return DB::transaction(function () use ($notification, $admin, $note): PayHereNotification {
            $locked = PayHereNotification::query()->whereKey($notification->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->outcome, [PayHereNotification::OUTCOME_HELD, PayHereNotification::OUTCOME_DEFERRED], true)) {
                throw new BillingException('Only held or deferred notifications can be dismissed.');
            }

            $locked->outcome = PayHereNotification::OUTCOME_IGNORED;
            $locked->outcome_reason = mb_substr('Dismissed by admin: '.$note, 0, 255);
            $locked->processed_at = now()->utc();
            $locked->save();

            $this->audit->record('billing.payhere.notification_dismissed', $admin, $locked->business, [
                'notification_id' => $locked->id,
            ]);

            return $locked;
        });
    }

    public function clearAdminFlag(PayHereAgreement $agreement, User $admin, string $note): PayHereAgreement
    {
        $this->assertAdmin($admin);
        $note = $this->clean($note, 500);
        if ($note === '') {
            throw new BillingException('Add a note describing how the issue was resolved.');
        }

        return DB::transaction(function () use ($agreement, $admin, $note): PayHereAgreement {
            $locked = PayHereAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            $meta = $locked->metadata ?? [];
            $meta['admin_resolutions'][] = [
                'reason' => $locked->admin_action_reason,
                'note' => $note,
                'admin_user_id' => $admin->id,
                'at' => now()->utc()->toIso8601String(),
            ];
            $locked->metadata = $meta;
            $locked->requires_admin_action = false;
            $locked->admin_action_reason = null;
            $locked->save();

            $this->audit->record('billing.payhere.admin_flag_cleared', $admin, $locked->business, [
                'agreement_id' => $locked->id,
            ]);

            return $locked;
        });
    }

    private function markCancelled(PayHereAgreement $agreement, ?User $admin, string $via, ?string $note = null): PayHereAgreement
    {
        $result = DB::transaction(function () use ($agreement, $admin, $via, $note): PayHereAgreement {
            $locked = PayHereAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PayHereAgreementStatus::Cancelled) {
                return $locked;
            }

            if (! $locked->status->isChargeable() && $locked->status !== PayHereAgreementStatus::Stopped) {
                throw new BillingException('This agreement is not active and cannot be cancelled.');
            }

            $locked->status = PayHereAgreementStatus::Cancelled;
            $locked->cancelled_at = now()->utc();
            $locked->requires_admin_action = false;
            $locked->admin_action_reason = null;
            $meta = $locked->metadata ?? [];
            $meta['cancelled_via'] = $via;
            if ($note !== null) {
                $meta['cancellation_note'] = $note;
            }
            $locked->metadata = $meta;
            $locked->save();

            $this->audit->record('billing.payhere.cancelled', $admin, $locked->business, [
                'agreement_id' => $locked->id,
                'via' => $via,
            ]);

            return $locked;
        });

        $business = Business::query()->find($result->business_id);
        $this->notifier->payHereCancelled($result, $business !== null ? $this->subscriptions->paidThroughFor($business) : null);

        return $result;
    }

    private function abandonStalePending(BillingOwner $owner): void
    {
        PayHereAgreement::query()
            ->where('billing_owner_id', $owner->id)
            ->where('status', PayHereAgreementStatus::PendingAuthorization->value)
            ->where('created_at', '<', now()->utc()->subMinutes($this->config->pendingTtlMinutes()))
            ->update([
                'status' => PayHereAgreementStatus::Abandoned->value,
                'abandoned_at' => now()->utc(),
                'updated_at' => now()->utc(),
            ]);
    }

    private function assertAdmin(User $admin): void
    {
        if (! $admin->isPlatformAdmin()) {
            throw new AccessDeniedHttpException('Only platform administrators can manage PayHere agreements.');
        }
    }

    private function clean(mixed $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string) $value) ?? '';

        return mb_substr(trim($value), 0, $max);
    }
}
