<?php

namespace App\Domain\Billing\PayHere;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Models\PayHereNotification;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionNotifier;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Verifies and applies PayHere Recurring API notifications (notify_url).
 *
 * Validation order: configuration → field format → merchant id → md5sig →
 * known order → environment/merchant of the agreement → amount and currency
 * against the immutable agreement amount → subscription id binding.
 *
 * md5sig signs merchant_id, order_id, payhere_amount, payhere_currency and
 * status_code only. payment_id, subscription_id, message_type and the
 * item_rec_* fields are NOT signed, so every successful callback of one
 * agreement carries the same signature and can be replayed with any of those
 * fields changed. Therefore:
 * - each PayHere payment_id can extend a subscription at most once, across all
 *   agreements (application check plus a partial unique index);
 * - the initial authorization is applied only once per agreement (the signed
 *   order_id + success status proves PayHere charged that order);
 * - a renewal is applied only when the Subscription Manager API confirms that
 *   exact payment id was RECEIVED for this agreement's order, amount and
 *   currency; otherwise it is held for reconciliation;
 * - unsigned message types cannot move the agreement into stopped/completed
 *   states — those reports are recorded and flagged for an admin to confirm.
 *
 * Unknown statuses/message types are recorded and never treated as success.
 */
class PayHereNotificationProcessor
{
    public const MESSAGE_AUTH_SUCCESS = 'AUTHORIZATION_SUCCESS';

    public const MESSAGE_AUTH_FAILED = 'AUTHORIZATION_FAILED';

    public const MESSAGE_INSTALLMENT_SUCCESS = 'RECURRING_INSTALLMENT_SUCCESS';

    public const MESSAGE_INSTALLMENT_FAILED = 'RECURRING_INSTALLMENT_FAILED';

    public const MESSAGE_COMPLETE = 'RECURRING_COMPLETE';

    public const MESSAGE_STOPPED = 'RECURRING_STOPPED';

    private const STATUS_SUCCESS = 2;

    private const STATUS_PENDING = 0;

    private const STATUS_CANCELLED = -1;

    private const STATUS_FAILED = -2;

    private const STATUS_CHARGEDBACK = -3;

    public function __construct(
        private readonly PayHereConfig $config,
        private readonly PayHereSignature $signature,
        private readonly PayHereSubscriptionApi $api,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly SubscriptionNotifier $notifier,
        private readonly BillingOwnerService $billingOwners,
    ) {}

    /**
     * @param  array<string, mixed>  $input  Raw POST fields (application/x-www-form-urlencoded)
     * @return array{http: int, outcome: string, message: string}
     */
    public function handle(array $input): array
    {
        if (! $this->config->canVerifyNotifications()) {
            Log::error('billing.payhere.notify.not_configured');

            return $this->result(503, 'unavailable', 'PayHere is not configured.');
        }

        try {
            $fields = $this->parse($input);
        } catch (InvalidArgumentException $e) {
            Log::warning('billing.payhere.notify.malformed', ['reason' => $e->getMessage()]);

            return $this->result(400, 'malformed', 'Malformed notification.');
        }

        if (! hash_equals($this->config->merchantId(), $fields['merchant_id'])) {
            Log::warning('billing.payhere.notify.merchant_mismatch', ['order_id' => $fields['order_id']]);

            return $this->result(403, 'rejected', 'Merchant mismatch.');
        }

        if (! $this->signature->verifyNotification(
            $fields['merchant_id'],
            $fields['order_id'],
            $fields['payhere_amount'],
            $fields['payhere_currency'],
            $fields['status_code_raw'],
            $fields['md5sig'],
        )) {
            Log::warning('billing.payhere.notify.invalid_signature', ['order_id' => $fields['order_id']]);

            return $this->result(403, 'rejected', 'Invalid signature.');
        }

        $dedupeKey = hash('sha256', implode('|', [
            $fields['order_id'],
            $fields['payment_id'] ?? '',
            $fields['status_code'],
            $fields['message_type'] ?? '',
        ]));

        $agreementId = PayHereAgreement::query()->where('order_id', $fields['order_id'])->value('id');
        if ($agreementId === null) {
            return $this->recordUnknownOrder($fields, $dedupeKey);
        }

        $followUps = [];
        $result = DB::transaction(function () use ($agreementId, $fields, $dedupeKey, &$followUps): array {
            /** @var PayHereAgreement $agreement */
            $agreement = PayHereAgreement::query()->whereKey($agreementId)->lockForUpdate()->firstOrFail();

            if (PayHereNotification::query()->where('dedupe_key', $dedupeKey)->exists()) {
                return $this->result(200, 'duplicate', 'Notification already processed.');
            }

            $notification = $this->newNotification($agreement, $fields, $dedupeKey);

            $rejection = $this->validateAgainstAgreement($agreement, $fields);
            if ($rejection !== null) {
                $notification->outcome = PayHereNotification::OUTCOME_REJECTED;
                $notification->outcome_reason = $rejection;
                $notification->save();
                $agreement->flagForAdmin('Rejected PayHere notification: '.$rejection);
                $agreement->save();
                $followUps[] = fn () => $this->notifier->payHereNeedsReview($agreement, 'notification:'.$notification->id, $rejection);

                Log::warning('billing.payhere.notify.rejected', [
                    'agreement_id' => $agreement->id,
                    'reason' => $rejection,
                ]);

                return $this->result(200, 'rejected', $rejection);
            }

            $this->noteRecurrenceDrift($agreement, $fields);

            $outcome = $this->dispatch($agreement, $notification, $fields, $followUps);
            $agreement->save();

            return $this->result(200, $outcome, 'Processed.');
        });

        foreach ($followUps as $followUp) {
            $followUp();
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function dispatch(PayHereAgreement $agreement, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $status = $fields['status_code'];
        $type = $fields['message_type'];

        if ($status === self::STATUS_CHARGEDBACK) {
            return $this->handleChargeback($agreement, $notification, $fields, $followUps);
        }

        return match ($type) {
            self::MESSAGE_AUTH_SUCCESS => match (true) {
                $status === self::STATUS_SUCCESS => $this->handleInitialSuccess($agreement, $notification, $fields, $followUps),
                $status === self::STATUS_PENDING => $this->recordOnly($notification, PayHereNotification::KIND_INITIAL, 'Authorization pending at PayHere.'),
                in_array($status, [self::STATUS_CANCELLED, self::STATUS_FAILED], true) => $this->handleAuthorizationFailed($agreement, $notification, $fields, $followUps),
                default => $this->recordOnly($notification, PayHereNotification::KIND_UNKNOWN, 'Unknown status code; recorded only.'),
            },
            self::MESSAGE_AUTH_FAILED => $status === self::STATUS_SUCCESS
                ? $this->hold($agreement, $notification, PayHereNotification::KIND_INITIAL, 'Contradictory notification: AUTHORIZATION_FAILED with success status.', $followUps)
                : $this->handleAuthorizationFailed($agreement, $notification, $fields, $followUps),
            self::MESSAGE_INSTALLMENT_SUCCESS => match (true) {
                $status === self::STATUS_SUCCESS => $this->handleRenewalSuccess($agreement, $notification, $fields, $followUps),
                $status === self::STATUS_PENDING => $this->recordOnly($notification, PayHereNotification::KIND_RENEWAL, 'Installment pending at PayHere.'),
                default => $this->hold($agreement, $notification, PayHereNotification::KIND_RENEWAL, 'Contradictory notification: installment success message with non-success status.', $followUps),
            },
            self::MESSAGE_INSTALLMENT_FAILED => $status === self::STATUS_SUCCESS
                ? $this->hold($agreement, $notification, PayHereNotification::KIND_RENEWAL, 'Contradictory notification: RECURRING_INSTALLMENT_FAILED with success status.', $followUps)
                : $this->handleRenewalFailed($agreement, $notification, $fields, $followUps),
            self::MESSAGE_STOPPED, self::MESSAGE_COMPLETE => $this->handleLifecycleReport($agreement, $notification, (string) $type, $followUps),
            default => $status === self::STATUS_SUCCESS
                ? $this->hold($agreement, $notification, PayHereNotification::KIND_UNKNOWN, 'Success status with missing or unknown message_type — not applied.', $followUps)
                : $this->recordOnly($notification, PayHereNotification::KIND_UNKNOWN, 'Unknown or missing message_type; recorded only.'),
        };
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function handleInitialSuccess(PayHereAgreement $agreement, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $notification->kind = PayHereNotification::KIND_INITIAL;

        if ($fields['payment_id'] === null) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_INITIAL, 'Successful authorization without payment_id.', $followUps);
        }

        if (! in_array($agreement->status, [
            PayHereAgreementStatus::PendingAuthorization,
            PayHereAgreementStatus::Abandoned,
            PayHereAgreementStatus::AuthorizationFailed,
        ], true) || $agreement->authorized_at !== null) {
            return $this->recordOnly($notification, PayHereNotification::KIND_INITIAL, 'Authorization already applied for this agreement.', PayHereNotification::OUTCOME_IGNORED);
        }

        if ($this->paymentAlreadyApplied((string) $fields['payment_id'])) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_INITIAL, 'Payment id is already applied to another subscription period.', $followUps);
        }

        if ($fields['subscription_id'] !== null
            && PayHereAgreement::query()
                ->where('payhere_subscription_id', $fields['subscription_id'])
                ->whereKeyNot($agreement->id)
                ->exists()
        ) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_INITIAL, 'PayHere subscription id is already bound to another agreement.', $followUps);
        }

        $business = Business::query()->find($agreement->business_id);
        if ($business === null || ! $business->is_active) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_INITIAL, 'Payment received for an inactive or missing business.', $followUps);
        }

        $otherChargeable = PayHereAgreement::query()
            ->where('billing_owner_id', $agreement->billing_owner_id)
            ->whereKeyNot($agreement->id)
            ->whereIn('status', array_map(fn ($s) => $s->value, PayHereAgreementStatus::chargeable()))
            ->exists();

        try {
            $subscription = $this->applyPayment($agreement, $business, $notification, $fields, PayHereNotification::KIND_INITIAL, 0);
        } catch (BillingException|InvalidArgumentException $e) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_INITIAL, 'Payment could not be applied: '.$e->getMessage(), $followUps);
        }

        $agreement->status = $agreement->cancelled_at !== null
            ? PayHereAgreementStatus::Cancelled
            : ($agreement->stopped_at !== null ? PayHereAgreementStatus::Stopped : PayHereAgreementStatus::Active);
        $agreement->authorized_at = now()->utc();
        $agreement->payhere_subscription_id = $fields['subscription_id'] ?? $agreement->payhere_subscription_id;
        $agreement->last_failure_reason = null;

        if ($otherChargeable) {
            $agreement->flagForAdmin('Duplicate PayHere recurring authorization for this billing owner — cancel one in PayHere.');
            $followUps[] = fn () => $this->notifier->payHereNeedsReview($agreement, 'agreement:'.$agreement->id.':duplicate', 'Duplicate recurring authorization for the same billing owner. Both payments were applied; cancel one agreement.');
        }

        $followUps[] = fn () => $this->notifier->payHereActivated($agreement, $subscription);

        $this->processDeferredRenewals($agreement, $business, $followUps);

        return PayHereNotification::OUTCOME_APPLIED;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function handleRenewalSuccess(PayHereAgreement $agreement, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $notification->kind = PayHereNotification::KIND_RENEWAL;

        if ($fields['payment_id'] === null) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_RENEWAL, 'Successful installment without payment_id.', $followUps);
        }

        if ($agreement->authorized_at === null) {
            $notification->outcome = PayHereNotification::OUTCOME_DEFERRED;
            $notification->outcome_reason = 'Installment received before the initial authorization; will apply once authorization is confirmed.';
            $notification->save();

            return PayHereNotification::OUTCOME_DEFERRED;
        }

        $business = Business::query()->find($agreement->business_id);
        if ($business === null || ! $business->is_active) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_RENEWAL, 'Renewal received for an inactive or missing business.', $followUps);
        }

        return $this->applyRenewal($agreement, $business, $notification, $fields, $followUps);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function applyRenewal(PayHereAgreement $agreement, Business $business, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $paymentId = (string) $fields['payment_id'];

        if ($this->paymentAlreadyApplied($paymentId)) {
            return $this->recordOnly($notification, PayHereNotification::KIND_RENEWAL, 'Payment already applied.', PayHereNotification::OUTCOME_IGNORED);
        }

        // item_rec_install_paid is unsigned and its ordering is not guaranteed, so it
        // is recorded for reconciliation but never used to accept or reject a payment.
        $verification = $this->verifyRenewal($agreement, $paymentId);
        if ($verification !== null) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_RENEWAL, $verification, $followUps);
        }

        try {
            $subscription = $this->applyPayment(
                $agreement,
                $business,
                $notification,
                $fields,
                PayHereNotification::KIND_RENEWAL,
                $this->config->renewalAnchorGraceDays(),
            );
        } catch (BillingException|InvalidArgumentException $e) {
            return $this->hold($agreement, $notification, PayHereNotification::KIND_RENEWAL, 'Payment could not be applied: '.$e->getMessage(), $followUps);
        }

        if ($agreement->status === PayHereAgreementStatus::PaymentFailed) {
            $agreement->status = PayHereAgreementStatus::Active;
        }
        $agreement->last_failure_reason = null;

        if (in_array($agreement->status, [PayHereAgreementStatus::Cancelled, PayHereAgreementStatus::Stopped, PayHereAgreementStatus::Completed], true)) {
            $agreement->flagForAdmin('PayHere charged a renewal after the agreement was '.$agreement->status->value.'. Payment was applied; confirm PayHere status.');
        }

        $followUps[] = fn () => $this->notifier->payHereRenewed($agreement, $subscription);

        return PayHereNotification::OUTCOME_APPLIED;
    }

    /**
     * Null when the renewal may be applied automatically, else the hold reason.
     */
    private function verifyRenewal(PayHereAgreement $agreement, string $paymentId): ?string
    {
        if (! $this->api->configured()) {
            return 'Subscription Manager API not configured, so this renewal cannot be independently confirmed. Reconcile it in the PayHere portal.';
        }

        if ($agreement->payhere_subscription_id === null) {
            return 'No PayHere subscription id is bound to this agreement, so the renewal cannot be confirmed via the API.';
        }

        try {
            $payments = $this->api->subscriptionPayments((string) $agreement->payhere_subscription_id);
        } catch (PayHereApiException $e) {
            return 'Renewal could not be confirmed via the PayHere API: '.$e->getMessage();
        }

        $matches = array_values(array_filter(
            $payments,
            fn (array $payment): bool => (string) ($payment['payment_id'] ?? '') === $paymentId,
        ));

        if ($matches === []) {
            return 'Payment id not found in PayHere API payment history for this subscription.';
        }

        if (count($matches) > 1) {
            return 'PayHere API returned more than one record for this payment id; ambiguous.';
        }

        $payment = $matches[0];

        if (! hash_equals($agreement->order_id, (string) ($payment['order_id'] ?? ''))) {
            return 'PayHere API reports this payment under a different or missing order id.';
        }

        $statusOk = strtoupper((string) ($payment['status'] ?? '')) === 'RECEIVED';
        $currencyOk = strtoupper((string) ($payment['currency'] ?? '')) === $agreement->currency;
        try {
            $amountOk = Money::compare(Money::of((string) ($payment['amount'] ?? ''), 'API amount'), (string) $agreement->amount) === 0;
        } catch (InvalidArgumentException) {
            $amountOk = false;
        }

        return $statusOk && $currencyOk && $amountOk
            ? null
            : 'PayHere API reports this payment with a different status, amount or currency.';
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function handleAuthorizationFailed(PayHereAgreement $agreement, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $notification->kind = PayHereNotification::KIND_INITIAL;

        if ($agreement->authorized_at !== null) {
            return $this->recordOnly($notification, PayHereNotification::KIND_INITIAL, 'Authorization failure received after a successful authorization; ignored as stale.', PayHereNotification::OUTCOME_IGNORED);
        }

        $agreement->status = PayHereAgreementStatus::AuthorizationFailed;
        $agreement->last_failure_at = now()->utc();
        $agreement->last_failure_reason = $fields['status_message'];

        $followUps[] = fn () => $this->notifier->payHereAuthorizationFailed($agreement, 'notification:'.$notification->id);

        return $this->recordOnly($notification, PayHereNotification::KIND_INITIAL, 'Authorization failed or cancelled at PayHere.');
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function handleRenewalFailed(PayHereAgreement $agreement, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $notification->kind = PayHereNotification::KIND_RENEWAL;

        if ($fields['payment_id'] !== null && $this->paymentAlreadyApplied((string) $fields['payment_id'])) {
            return $this->recordOnly($notification, PayHereNotification::KIND_RENEWAL, 'Failure for a payment that already succeeded; ignored as stale.', PayHereNotification::OUTCOME_IGNORED);
        }

        $agreement->last_failure_at = now()->utc();
        $agreement->last_failure_reason = $fields['status_message'];
        if (in_array($agreement->status, [PayHereAgreementStatus::Active, PayHereAgreementStatus::PaymentFailed], true)) {
            $agreement->status = PayHereAgreementStatus::PaymentFailed;
        }

        $dedupe = 'agreement:'.$agreement->id.':failed:'.now('Asia/Colombo')->format('Y-m-d');
        $followUps[] = fn () => $this->notifier->payHereRenewalFailed($agreement, $dedupe);

        return $this->recordOnly($notification, PayHereNotification::KIND_RENEWAL, 'Recurring installment failed; no period extended.');
    }

    /**
     * message_type is unsigned: any captured callback for this order can be
     * relabelled RECURRING_STOPPED/RECURRING_COMPLETE. The report is recorded and
     * flagged; an admin confirms in the PayHere portal and marks the agreement
     * cancelled. Paid access is unaffected either way.
     *
     * @param  list<callable>  $followUps
     */
    private function handleLifecycleReport(PayHereAgreement $agreement, PayHereNotification $notification, string $type, array &$followUps): string
    {
        if ($agreement->status === PayHereAgreementStatus::Cancelled) {
            return $this->recordOnly($notification, PayHereNotification::KIND_LIFECYCLE, 'PayHere reported '.$type.' for an agreement already cancelled.');
        }

        $reason = 'PayHere reported '.$type.'. message_type is not signed — confirm the subscription status in the PayHere portal, then mark the agreement cancelled.';
        $agreement->flagForAdmin($reason);
        $followUps[] = fn () => $this->notifier->payHereNeedsReview($agreement, 'notification:'.$notification->id, $reason);

        return $this->recordOnly($notification, PayHereNotification::KIND_LIFECYCLE, 'Lifecycle report recorded for admin confirmation; agreement state unchanged.');
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<callable>  $followUps
     */
    private function handleChargeback(PayHereAgreement $agreement, PayHereNotification $notification, array $fields, array &$followUps): string
    {
        $notification->kind = PayHereNotification::KIND_LIFECYCLE;
        $paymentId = $fields['payment_id'];

        if ($paymentId !== null) {
            PayHereNotification::query()
                ->where('agreement_id', $agreement->id)
                ->where('payhere_payment_id', $paymentId)
                ->where('status_code', self::STATUS_SUCCESS)
                ->whereNull('reversed_at')
                ->update(['reversed_at' => now()->utc(), 'updated_at' => now()->utc()]);
        }

        $agreement->flagForAdmin('Chargeback reported for payment '.($paymentId ?? 'unknown').'. Access is not revoked automatically — decide per approved policy.');
        $followUps[] = fn () => $this->notifier->payHereChargeback($agreement, (string) ($paymentId ?? 'unknown'));

        return $this->recordOnly($notification, PayHereNotification::KIND_LIFECYCLE, 'Chargeback recorded; admin review required.');
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function applyPayment(
        PayHereAgreement $agreement,
        Business $business,
        PayHereNotification $notification,
        array $fields,
        string $kind,
        int $anchorGraceDays,
    ): BillingSubscription {
        $paymentId = (string) $fields['payment_id'];
        $confirmedAmount = Money::of($fields['payhere_amount'], 'PayHere amount');

        $owner = $this->billingOwners->resolveForBusiness($business);
        if ((int) $owner->id !== (int) $agreement->billing_owner_id) {
            throw new BillingException('The business billing owner no longer matches the PayHere agreement.');
        }

        $subscription = $this->subscriptions->activateNextPaidPeriod(
            business: $business,
            idempotencyKey: 'payhere_payment:'.$paymentId,
            paidAmount: $confirmedAmount,
            paidCurrency: $fields['payhere_currency'],
            paymentReference: 'payhere:'.$paymentId,
            paymentMethod: 'payhere_recurring',
            actor: null,
            anchorGraceDays: $anchorGraceDays,
            metadata: [
                'payhere_order_id' => $agreement->order_id,
                'payhere_payment_id' => $paymentId,
                'payhere_subscription_id' => $fields['subscription_id'],
                'payhere_kind' => $kind,
                'payhere_environment' => $agreement->environment,
            ],
        );

        $notification->kind = $kind;
        $notification->outcome = PayHereNotification::OUTCOME_APPLIED;
        $notification->outcome_reason = null;
        $notification->billing_subscription_id = $subscription->id;
        $notification->processed_at = now()->utc();
        $notification->save();

        $agreement->latest_billing_subscription_id = $subscription->id;
        $agreement->last_payment_at = now()->utc();
        $agreement->payment_method = $fields['method'] ?? $agreement->payment_method;
        $agreement->installments_paid = $agreement->installments_paid + 1;
        if ($fields['item_rec_date_next'] !== null) {
            $agreement->next_charge_date = $fields['item_rec_date_next'];
        }

        return $subscription;
    }

    /**
     * @param  list<callable>  $followUps
     */
    private function processDeferredRenewals(PayHereAgreement $agreement, Business $business, array &$followUps): void
    {
        $deferred = PayHereNotification::query()
            ->where('agreement_id', $agreement->id)
            ->where('outcome', PayHereNotification::OUTCOME_DEFERRED)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($deferred as $pending) {
            $this->applyRenewal($agreement, $business, $pending, [
                'payment_id' => $pending->payhere_payment_id,
                'payhere_amount' => (string) $pending->confirmed_amount,
                'payhere_currency' => (string) $pending->confirmed_currency,
                'subscription_id' => $pending->payhere_subscription_id,
                'method' => $pending->payment_method,
                'item_rec_install_paid' => $pending->item_rec_install_paid,
                'item_rec_date_next' => $pending->item_rec_date_next?->format('Y-m-d'),
            ], $followUps);
        }
    }

    private function paymentAlreadyApplied(string $paymentId): bool
    {
        return PayHereNotification::query()
            ->where('payhere_payment_id', $paymentId)
            ->whereIn('outcome', [PayHereNotification::OUTCOME_APPLIED, PayHereNotification::OUTCOME_RESOLVED])
            ->exists()
            || BillingSubscription::query()->where('idempotency_key', 'payhere_payment:'.$paymentId)->exists();
    }

    /**
     * @param  list<callable>  $followUps
     */
    private function hold(PayHereAgreement $agreement, PayHereNotification $notification, string $kind, string $reason, array &$followUps): string
    {
        $notification->kind = $kind;
        $notification->outcome = PayHereNotification::OUTCOME_HELD;
        $notification->outcome_reason = mb_substr($reason, 0, 255);
        $notification->processed_at = now()->utc();
        $notification->save();

        $agreement->flagForAdmin('PayHere payment held for review: '.$reason);
        $followUps[] = fn () => $this->notifier->payHereNeedsReview($agreement, 'notification:'.$notification->id, $reason);

        Log::warning('billing.payhere.notify.held', [
            'agreement_id' => $agreement->id,
            'notification_id' => $notification->id,
            'reason' => $reason,
        ]);

        return PayHereNotification::OUTCOME_HELD;
    }

    private function recordOnly(PayHereNotification $notification, string $kind, string $reason, string $outcome = PayHereNotification::OUTCOME_RECORDED): string
    {
        $notification->kind = $kind;
        $notification->outcome = $outcome;
        $notification->outcome_reason = mb_substr($reason, 0, 255);
        $notification->processed_at = now()->utc();
        $notification->save();

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function validateAgainstAgreement(PayHereAgreement $agreement, array $fields): ?string
    {
        if ($agreement->environment !== $this->config->environment()) {
            return 'Notification environment ('.$this->config->environment().') does not match the agreement ('.$agreement->environment.').';
        }

        if (! hash_equals((string) $agreement->merchant_id, $fields['merchant_id'])) {
            return 'Merchant id does not match the agreement.';
        }

        if ($fields['payhere_currency'] !== $agreement->currency) {
            return 'Currency mismatch: expected '.$agreement->currency.'.';
        }

        if (Money::compare(Money::of($fields['payhere_amount'], 'PayHere amount'), (string) $agreement->amount) !== 0) {
            return 'Amount mismatch: expected '.$agreement->amount.' '.$agreement->currency.'.';
        }

        if ($fields['subscription_id'] !== null
            && $agreement->payhere_subscription_id !== null
            && ! hash_equals((string) $agreement->payhere_subscription_id, $fields['subscription_id'])
        ) {
            return 'PayHere subscription id does not match the agreement.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function noteRecurrenceDrift(PayHereAgreement $agreement, array $fields): void
    {
        $recurrence = $fields['item_recurrence'];
        $duration = $fields['item_duration'];

        if (($recurrence !== null && strcasecmp($recurrence, $agreement->recurrence) !== 0)
            || ($duration !== null && strcasecmp($duration, $agreement->duration) !== 0)
        ) {
            $agreement->flagForAdmin('PayHere reported a recurrence/duration different from the agreement. Each payment still extends exactly one month.');
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function newNotification(PayHereAgreement $agreement, array $fields, string $dedupeKey): PayHereNotification
    {
        return new PayHereNotification([
            'dedupe_key' => $dedupeKey,
            'agreement_id' => $agreement->id,
            'business_id' => $agreement->business_id,
            'billing_owner_id' => $agreement->billing_owner_id,
            'order_id' => $fields['order_id'],
            'payhere_payment_id' => $fields['payment_id'],
            'payhere_subscription_id' => $fields['subscription_id'],
            'message_type' => $fields['message_type'],
            'status_code' => $fields['status_code'],
            'status_message' => $fields['status_message'],
            'kind' => PayHereNotification::KIND_UNKNOWN,
            'expected_amount' => (string) $agreement->amount,
            'expected_currency' => $agreement->currency,
            'confirmed_amount' => $this->safeAmount($fields['payhere_amount']),
            'confirmed_currency' => $fields['payhere_currency'],
            'signature_verified' => true,
            'outcome' => PayHereNotification::OUTCOME_RECORDED,
            'payment_method' => $fields['method'],
            'item_rec_status' => $fields['item_rec_status'],
            'item_rec_date_next' => $fields['item_rec_date_next'],
            'item_rec_install_paid' => $fields['item_rec_install_paid'],
            'received_at' => now()->utc(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{http: int, outcome: string, message: string}
     */
    private function recordUnknownOrder(array $fields, string $dedupeKey): array
    {
        $now = now()->utc();
        $inserted = PayHereNotification::query()->insertOrIgnore([
            'dedupe_key' => $dedupeKey,
            'order_id' => $fields['order_id'],
            'payhere_payment_id' => $fields['payment_id'],
            'payhere_subscription_id' => $fields['subscription_id'],
            'message_type' => $fields['message_type'],
            'status_code' => $fields['status_code'],
            'status_message' => $fields['status_message'],
            'kind' => PayHereNotification::KIND_UNKNOWN,
            'confirmed_amount' => $this->safeAmount($fields['payhere_amount']),
            'confirmed_currency' => $fields['payhere_currency'],
            'signature_verified' => true,
            'outcome' => PayHereNotification::OUTCOME_REJECTED,
            'outcome_reason' => 'Unknown order_id.',
            'payment_method' => $fields['method'],
            'received_at' => $now,
            'processed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Log::warning('billing.payhere.notify.unknown_order', ['order_id' => $fields['order_id']]);

        if ($inserted > 0) {
            $this->notifier->unknownPayHereOrder($fields['order_id']);
        }

        return $this->result(200, 'rejected', 'Unknown order.');
    }

    /**
     * Strict parsing of the documented notification fields. Card holder name,
     * card number and expiry are deliberately discarded.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function parse(array $input): array
    {
        $required = ['merchant_id', 'order_id', 'payhere_amount', 'payhere_currency', 'status_code', 'md5sig'];
        foreach ($required as $key) {
            if (! isset($input[$key]) || ! is_string($input[$key]) || trim($input[$key]) === '') {
                throw new InvalidArgumentException('Missing or invalid field: '.$key);
            }
        }

        $merchantId = trim($input['merchant_id']);
        $orderId = trim($input['order_id']);
        $amount = trim($input['payhere_amount']);
        $currency = trim($input['payhere_currency']);
        $statusRaw = trim($input['status_code']);
        $md5sig = trim($input['md5sig']);

        if (preg_match('/^[0-9A-Za-z]{1,32}$/', $merchantId) !== 1) {
            throw new InvalidArgumentException('Invalid merchant_id format.');
        }
        if (preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $orderId) !== 1) {
            throw new InvalidArgumentException('Invalid order_id format.');
        }
        if (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) !== 1) {
            throw new InvalidArgumentException('Invalid payhere_amount format.');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('Invalid payhere_currency format.');
        }
        if (preg_match('/^-?\d{1,2}$/', $statusRaw) !== 1) {
            throw new InvalidArgumentException('Invalid status_code format.');
        }
        if (preg_match('/^[0-9A-Fa-f]{32}$/', $md5sig) !== 1) {
            throw new InvalidArgumentException('Invalid md5sig format.');
        }

        $messageType = $this->optional($input, 'message_type', '/^[A-Z_]{1,48}$/');
        $date = $this->optional($input, 'item_rec_date_next', '/^\d{4}-\d{2}-\d{2}$/');
        if ($date !== null && CarbonImmutable::createFromFormat('Y-m-d', $date) === false) {
            $date = null;
        }

        $installPaid = $this->optional($input, 'item_rec_install_paid', '/^\d{1,6}$/');
        $recStatus = $this->optional($input, 'item_rec_status', '/^-?\d{1,2}$/');

        return [
            'merchant_id' => $merchantId,
            'order_id' => $orderId,
            'payhere_amount' => $amount,
            'payhere_currency' => $currency,
            'status_code_raw' => $statusRaw,
            'status_code' => (int) $statusRaw,
            'md5sig' => $md5sig,
            'payment_id' => $this->optional($input, 'payment_id', '/^[0-9A-Za-z_\-]{1,64}$/'),
            'subscription_id' => $this->optional($input, 'subscription_id', '/^[0-9A-Za-z_\-]{1,64}$/'),
            'message_type' => $messageType,
            'status_message' => $this->optionalText($input, 'status_message', 255),
            'method' => $this->optional($input, 'method', '/^[A-Z_]{1,32}$/'),
            'item_recurrence' => $this->optionalText($input, 'item_recurrence', 32),
            'item_duration' => $this->optionalText($input, 'item_duration', 32),
            'item_rec_status' => $recStatus !== null ? (int) $recStatus : null,
            'item_rec_date_next' => $date,
            'item_rec_install_paid' => $installPaid !== null ? (int) $installPaid : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function optional(array $input, string $key, string $pattern): ?string
    {
        $value = $input[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' && preg_match($pattern, $value) === 1 ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function optionalText(array $input, string $key, int $max): ?string
    {
        $value = $input[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function safeAmount(string $amount): ?string
    {
        try {
            return Money::of($amount, 'Amount');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array{http: int, outcome: string, message: string}
     */
    private function result(int $http, string $outcome, string $message): array
    {
        return ['http' => $http, 'outcome' => $outcome, 'message' => $message];
    }
}
