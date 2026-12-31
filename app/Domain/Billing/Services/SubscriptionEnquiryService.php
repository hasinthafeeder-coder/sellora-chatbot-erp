<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Enums\SubscriptionEnquiryStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Billing\Models\SubscriptionEnquiryEvent;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Enquiry-based subscription sales with manual (offline) payment verification.
 *
 * No payment gateway is involved. Submitting an enquiry, expecting a transfer, or
 * reviewing evidence never grants entitlements: only a platform admin can verify
 * payment and then activate, and activation reuses SubscriptionBillingService so
 * overlap checks, idempotency and one-time welcome credits stay authoritative.
 */
class SubscriptionEnquiryService
{
    /** Private disk; slips are only streamed through authorized controllers. */
    public const SLIP_DISK = 'payment_evidence';

    private const DUPLICATE_WINDOW_HOURS = 24;

    /** Statuses of an unfinished payment. A billing owner may have one at a time. */
    private const PAYMENT_STATUSES = [
        SubscriptionEnquiryStatus::AwaitingBankTransfer,
        SubscriptionEnquiryStatus::PaymentUnderReview,
        SubscriptionEnquiryStatus::PaymentVerified,
    ];

    public function __construct(
        private readonly SubscriptionPlanCatalog $plans,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly SecurityAuditLogger $audit,
        private readonly SubscriptionPricing $pricing,
        private readonly SubscriptionNotifier $notifier,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionStatusService $subscriptionStatus,
    ) {}

    /**
     * Platform bank account shown to paying tenants, or null while it is not configured.
     *
     * @return array{bank_name: string, branch: string, account_name: string, account_number: string}|null
     */
    public function bankDetails(): ?array
    {
        $details = [];
        foreach (['bank_name', 'branch', 'account_name', 'account_number'] as $key) {
            $details[$key] = trim((string) config('sellora.billing.bank_transfer.'.$key, ''));
        }

        return $details['bank_name'] === '' || $details['account_name'] === '' || $details['account_number'] === ''
            ? null
            : $details;
    }

    /**
     * Why this business cannot start a bank-transfer payment now, or null when it can.
     */
    public function bankTransferBlocker(Business $business): ?string
    {
        if (! $this->plans->enquiryModeEnabled() || $this->plans->offeredPlans() === []) {
            return 'Bank transfer is not available right now.';
        }

        if ($this->bankDetails() === null) {
            return 'Our bank details are not set up yet. Please contact us to pay by bank transfer.';
        }

        $status = $this->subscriptionStatus->forBusiness($business);
        if ($status['auto_renews'] || $status['state'] === SubscriptionStatusService::STATE_PENDING) {
            return 'Your subscription is paid by card. Cancel automatic renewal first if you want to pay by bank transfer.';
        }

        return null;
    }

    /**
     * The unfinished payment of the business's billing owner, if there is one.
     */
    public function openPaymentRequest(Business $business): ?SubscriptionEnquiry
    {
        return $this->ownedBy($this->billingOwners->resolveForBusiness($business))
            ->whereIn('status', self::PAYMENT_STATUSES)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Collection<int, SubscriptionEnquiry>
     */
    public function paymentRequests(Business $business, int $limit = 10): Collection
    {
        return $this->ownedBy($this->billingOwners->resolveForBusiness($business))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function findOwned(Business $business, int $enquiryId): ?SubscriptionEnquiry
    {
        return $this->ownedBy($this->billingOwners->resolveForBusiness($business))
            ->whereKey($enquiryId)
            ->first();
    }

    /**
     * Start a bank-transfer payment for the billing owner. Price and plan come from the
     * server. Repeated calls return the payment that is already open.
     */
    public function requestBankTransfer(Business $business, User $user, string $contactNumber): SubscriptionEnquiry
    {
        $owner = $this->billingOwners->assertUserOwnsBusinessBilling($user, $business);

        return DB::transaction(function () use ($business, $user, $contactNumber, $owner): SubscriptionEnquiry {
            // One owner can submit from several businesses at once.
            $this->billingOwners->lockForUpdate($owner);

            $open = $this->openPaymentRequest($business);
            if ($open !== null) {
                return $open;
            }

            $blocker = $this->bankTransferBlocker($business);
            if ($blocker !== null) {
                throw new BillingException($blocker);
            }

            $plan = $this->plans->offeredPlans()[0];
            $email = mb_strtolower(trim((string) $user->email));

            $enquiry = $this->createWithUniqueReference([
                'status' => SubscriptionEnquiryStatus::AwaitingBankTransfer,
                'plan_code' => $plan['plan_code'],
                'plan_name' => $plan['product_name'],
                'quoted_amount' => $plan['display_amount'],
                'currency' => $plan['currency'],
                'full_name' => $this->clean($user->name, 120),
                'business_name' => $this->clean($business->name, 160),
                'email' => $email,
                'contact_number' => $this->clean($contactNumber, 40),
                'duplicate_fingerprint' => $this->fingerprint($email, $plan['plan_code']),
                'submitted_by_user_id' => $user->id,
                'submitted_business_id' => $business->id,
                'business_id' => $business->id,
            ]);
            $enquiry->bank_transfer_requested_at = now()->utc();
            $enquiry->save();

            $this->recordEvent($enquiry, $user, 'payment_requested', null, $enquiry->status);
            $this->audit->record('billing.bank_transfer.requested', $user, $business, [
                'enquiry_id' => $enquiry->id,
                'reference' => $enquiry->reference,
                'amount' => (string) $enquiry->quoted_amount,
                'currency' => $enquiry->currency,
            ]);

            return $enquiry;
        });
    }

    /**
     * Attach the customer's slip to the open payment and send it for review.
     * A slip is only a claim: it never verifies the payment.
     */
    public function submitTransferSlip(
        Business $business,
        User $user,
        string $slipPath,
        string $originalName,
        ?string $customerReference = null,
    ): SubscriptionEnquiry {
        $owner = $this->billingOwners->assertUserOwnsBusinessBilling($user, $business);

        return DB::transaction(function () use ($business, $user, $slipPath, $originalName, $customerReference, $owner): SubscriptionEnquiry {
            $this->billingOwners->lockForUpdate($owner);

            $open = $this->openPaymentRequest($business);
            if ($open === null) {
                throw new BillingException('Create a payment request before uploading a slip.');
            }

            $locked = $this->lock($open);
            if ($locked->status !== SubscriptionEnquiryStatus::AwaitingBankTransfer) {
                throw new BillingException('We already have your slip and are checking the payment.');
            }

            $from = $locked->status;
            $locked->status = SubscriptionEnquiryStatus::PaymentUnderReview;
            $locked->evidence_path = $slipPath;
            $locked->evidence_original_name = $this->cleanNullable(basename($originalName), 200);
            $locked->customer_reference = $this->cleanNullable($customerReference, 120);
            $locked->customer_message = null;
            $locked->payment_evidence_received_at = now()->utc();
            $locked->save();

            // Earlier slips stay on disk; their paths stay in these events.
            $event = $this->recordEvent($locked, $user, 'slip_submitted', $from, $locked->status, null, [
                'evidence_path' => $slipPath,
            ]);
            $this->audit->record('billing.bank_transfer.slip_submitted', $user, $locked->business, [
                'enquiry_id' => $locked->id,
                'reference' => $locked->reference,
            ]);
            $this->notifier->transferSlipSubmitted($locked, 'event:'.$event->id);

            return $locked;
        });
    }

    /**
     * @param  array{
     *     plan_code: string,
     *     full_name: string,
     *     business_name: string,
     *     email: string,
     *     contact_number: string,
     *     estimated_requirements?: string|null,
     *     message?: string|null
     * }  $data
     * @return array{enquiry: SubscriptionEnquiry, duplicate: bool}
     */
    public function submit(array $data, ?User $submitter = null, ?Business $submitterBusiness = null): array
    {
        $plan = $this->plans->find((string) ($data['plan_code'] ?? ''));
        if ($plan === null) {
            throw new InvalidArgumentException('The selected plan is not available.');
        }

        $email = mb_strtolower(trim((string) $data['email']));
        $fingerprint = $this->fingerprint($email, $plan['plan_code']);

        $lock = Cache::lock('subscription-enquiry:'.$fingerprint, 10);

        try {
            $result = $this->submitLocked($lock, $data, $plan, $email, $fingerprint, $submitter, $submitterBusiness);
        } catch (LockTimeoutException) {
            throw new BillingException('We are already processing an enquiry for this email address. Please wait a moment and try again.');
        }

        if (! $result['duplicate']) {
            $this->audit->record('billing.subscription_enquiry.submitted', $submitter, $submitterBusiness, [
                'enquiry_id' => $result['enquiry']->id,
                'reference' => $result['enquiry']->reference,
            ]);
            $this->notifier->enquirySubmitted($result['enquiry']);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $plan
     * @return array{enquiry: SubscriptionEnquiry, duplicate: bool}
     */
    private function submitLocked(Lock $lock, array $data, array $plan, string $email, string $fingerprint, ?User $submitter, ?Business $submitterBusiness): array
    {
        return $lock->block(5, function () use ($data, $plan, $email, $fingerprint, $submitter, $submitterBusiness): array {
            $duplicate = SubscriptionEnquiry::query()
                ->where('duplicate_fingerprint', $fingerprint)
                ->whereIn('status', array_map(fn ($s) => $s->value, SubscriptionEnquiryStatus::openStatuses()))
                ->where('created_at', '>=', now()->subHours(self::DUPLICATE_WINDOW_HOURS))
                ->orderByDesc('id')
                ->first();

            if ($duplicate !== null) {
                return ['enquiry' => $duplicate, 'duplicate' => true];
            }

            $enquiry = $this->createWithUniqueReference([
                'status' => SubscriptionEnquiryStatus::New,
                'plan_code' => $plan['plan_code'],
                'plan_name' => $plan['product_name'],
                'quoted_amount' => $plan['display_amount'],
                'currency' => $plan['currency'],
                'full_name' => $this->clean($data['full_name'], 120),
                'business_name' => $this->clean($data['business_name'], 160),
                'email' => $email,
                'contact_number' => $this->clean($data['contact_number'], 40),
                'estimated_requirements' => $this->cleanNullable($data['estimated_requirements'] ?? null, 2000),
                'message' => $this->cleanNullable($data['message'] ?? null, 2000),
                'duplicate_fingerprint' => $fingerprint,
                'submitted_by_user_id' => $submitter?->id,
                'submitted_business_id' => $submitterBusiness?->id,
                'business_id' => $submitterBusiness?->id,
            ]);

            $this->recordEvent($enquiry, null, 'submitted', null, SubscriptionEnquiryStatus::New);

            Log::info('billing.subscription_enquiry.submitted', [
                'enquiry_id' => $enquiry->id,
                'plan_code' => $enquiry->plan_code,
                'authenticated' => $submitter !== null,
            ]);

            return ['enquiry' => $enquiry, 'duplicate' => false];
        });
    }

    /**
     * @return LengthAwarePaginator<int, SubscriptionEnquiry>
     */
    public function paginateForAdmin(?SubscriptionEnquiryStatus $status = null, ?string $search = null, int $perPage = 25): LengthAwarePaginator
    {
        return SubscriptionEnquiry::query()
            ->with(['assignedAdmin:id,name', 'business:id,name'])
            ->when($status !== null, fn ($q) => $q->where('status', $status->value))
            ->when($search !== null && trim($search) !== '', function ($q) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $search)).'%';
                $q->where(function ($inner) use ($term): void {
                    $inner->where('reference', 'like', $term)
                        ->orWhere('full_name', 'like', $term)
                        ->orWhere('business_name', 'like', $term)
                        ->orWhere('email', 'like', $term);
                });
            })
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Enquiries visible to a tenant workspace: only those tied to the given business.
     *
     * @return Collection<int, SubscriptionEnquiry>
     */
    public function recentForBusiness(Business $business, int $limit = 5): Collection
    {
        return SubscriptionEnquiry::query()
            ->where(function ($q) use ($business): void {
                $q->where('business_id', $business->id)
                    ->orWhere('submitted_business_id', $business->id);
            })
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * $note stays internal. $customerMessage is shown and emailed to the customer.
     */
    public function transition(
        SubscriptionEnquiry $enquiry,
        SubscriptionEnquiryStatus $target,
        User $admin,
        ?string $note = null,
        ?string $customerMessage = null,
    ): SubscriptionEnquiry {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($enquiry, $target, $admin, $note, $customerMessage): SubscriptionEnquiry {
            $locked = $this->lock($enquiry);
            $from = $locked->status;

            if ($from === $target) {
                return $locked;
            }

            if (! $from->canTransitionTo($target)) {
                throw new BillingException(sprintf(
                    'Cannot move an enquiry from "%s" to "%s".',
                    $from->label(),
                    $target->label(),
                ));
            }

            $now = now()->utc();
            match ($target) {
                SubscriptionEnquiryStatus::Contacted => $locked->contacted_at ??= $now,
                SubscriptionEnquiryStatus::AwaitingBankTransfer => $locked->bank_transfer_requested_at ??= $now,
                SubscriptionEnquiryStatus::PaymentUnderReview => $locked->payment_evidence_received_at ??= $now,
                SubscriptionEnquiryStatus::Rejected => $locked->rejected_at = $now,
                SubscriptionEnquiryStatus::Closed => $locked->closed_at = $now,
                default => null,
            };

            $locked->status = $target;
            $locked->customer_message = $this->cleanNullable($customerMessage, 500);
            $locked->save();

            $event = $this->recordEvent($locked, $admin, 'status_changed', $from, $target, $note, $locked->customer_message !== null
                ? ['customer_message' => $locked->customer_message]
                : []);
            $this->audit->record('billing.subscription_enquiry.status_changed', $admin, $locked->business, [
                'enquiry_id' => $locked->id,
                'from_status' => $from->value,
                'to_status' => $target->value,
            ]);

            if (in_array($target, [
                SubscriptionEnquiryStatus::Contacted,
                SubscriptionEnquiryStatus::AwaitingBankTransfer,
                SubscriptionEnquiryStatus::PaymentUnderReview,
                SubscriptionEnquiryStatus::Rejected,
                SubscriptionEnquiryStatus::Closed,
            ], true)) {
                $this->notifier->enquiryStatusChanged($locked, 'event:'.$event->id);
            }

            return $locked->refresh();
        });
    }

    public function addNote(SubscriptionEnquiry $enquiry, User $admin, string $note): SubscriptionEnquiryEvent
    {
        $this->assertAdmin($admin);
        $note = $this->clean($note, 2000);
        if ($note === '') {
            throw new InvalidArgumentException('Note cannot be empty.');
        }

        return $this->recordEvent($enquiry, $admin, 'note', null, null, $note);
    }

    public function assignToSelf(SubscriptionEnquiry $enquiry, User $admin): SubscriptionEnquiry
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($enquiry, $admin): SubscriptionEnquiry {
            $locked = $this->lock($enquiry);
            $locked->assigned_admin_user_id = $admin->id;
            $locked->save();

            $this->recordEvent($locked, $admin, 'assigned', null, null, null, ['assigned_admin_user_id' => $admin->id]);

            return $locked->refresh();
        });
    }

    /**
     * Owner of the business's billing account, for admin cross-checking before linking.
     *
     * @return array{owner: User|null, mismatch_reasons: list<string>}
     */
    public function linkReview(SubscriptionEnquiry $enquiry, Business $business): array
    {
        try {
            $owner = $this->billingOwners->resolveForBusiness($business);
            $ownerUser = User::query()->find($owner->owner_user_id);
        } catch (InvalidArgumentException) {
            $ownerUser = null;
        }

        $reasons = [];
        if ($ownerUser === null) {
            $reasons[] = 'The business has no active member who can own its billing.';
        }
        if ($enquiry->submitted_business_id !== null && (int) $enquiry->submitted_business_id !== (int) $business->id) {
            $reasons[] = 'The enquiry was submitted from a different business workspace.';
        }

        if ($enquiry->submitted_business_id === null
            && $ownerUser !== null
            && mb_strtolower((string) $ownerUser->email) !== mb_strtolower((string) $enquiry->email)
        ) {
            $reasons[] = 'The business billing owner email does not match the enquiry email.';
        }

        return ['owner' => $ownerUser, 'mismatch_reasons' => $reasons];
    }

    /**
     * Choose the tenant business that will be provisioned on activation.
     * A mismatch with the submitting workspace or owner email requires explicit confirmation.
     */
    public function linkBusiness(SubscriptionEnquiry $enquiry, Business $business, User $admin, bool $confirmMismatch = false): SubscriptionEnquiry
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($enquiry, $business, $admin, $confirmMismatch): SubscriptionEnquiry {
            $locked = $this->lock($enquiry);
            if ($locked->status->isTerminal()) {
                throw new BillingException('A closed, rejected or approved enquiry cannot be re-linked.');
            }

            $review = $this->linkReview($locked, $business);
            if ($review['mismatch_reasons'] !== [] && ! $confirmMismatch) {
                throw new BillingException(
                    'Confirm the business link: '.implode(' ', $review['mismatch_reasons'])
                );
            }

            $locked->business_id = $business->id;
            $locked->save();

            $this->recordEvent($locked, $admin, 'business_linked', null, null, null, [
                'business_id' => $business->id,
                'billing_owner_user_id' => $review['owner']?->id,
                'mismatch_confirmed' => $review['mismatch_reasons'] !== [],
                'mismatch_reasons' => $review['mismatch_reasons'],
            ]);
            $this->audit->record('billing.subscription_enquiry.business_linked', $admin, $business, [
                'enquiry_id' => $locked->id,
                'mismatch_confirmed' => $review['mismatch_reasons'] !== [],
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Record that an admin manually verified the offline bank transfer.
     * Does not activate anything by itself.
     */
    public function verifyPayment(
        SubscriptionEnquiry $enquiry,
        User $admin,
        string $bankReference,
        string $receivedAmount,
        string $receivedCurrency,
        ?string $note = null,
    ): SubscriptionEnquiry {
        $this->assertAdmin($admin);
        $bankReference = AdminCreditTopUpService::normalizeReference($this->clean($bankReference, 120));
        if ($bankReference === '') {
            throw new InvalidArgumentException('A bank transfer reference is required to verify payment.');
        }

        $receivedAmount = trim($receivedAmount);
        if (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $receivedAmount) !== 1) {
            throw new InvalidArgumentException('Enter the exact amount received, for example 2990.00.');
        }
        $receivedAmount = Money::of($receivedAmount, 'Received amount');

        $receivedCurrency = strtoupper(trim($receivedCurrency));
        if (preg_match('/^[A-Z]{3}$/', $receivedCurrency) !== 1) {
            throw new InvalidArgumentException('Enter the 3-letter currency of the amount received.');
        }

        try {
            // Same lock as credit top-ups, so one transfer cannot pay for both.
            return AdminCreditTopUpService::referenceLock($bankReference)->block(
                10,
                fn (): SubscriptionEnquiry => $this->verifyPaymentLocked($enquiry, $admin, $bankReference, $receivedAmount, $receivedCurrency, $note),
            );
        } catch (LockTimeoutException) {
            throw new BillingException('Another payment with this bank reference is being saved. Try again.');
        } catch (UniqueConstraintViolationException) {
            throw new BillingException('This bank reference was already used for another payment.');
        }
    }

    private function verifyPaymentLocked(
        SubscriptionEnquiry $enquiry,
        User $admin,
        string $bankReference,
        string $receivedAmount,
        string $receivedCurrency,
        ?string $note,
    ): SubscriptionEnquiry {
        return DB::transaction(function () use ($enquiry, $admin, $bankReference, $receivedAmount, $receivedCurrency, $note): SubscriptionEnquiry {
            $locked = $this->lock($enquiry);

            if ($locked->status === SubscriptionEnquiryStatus::Approved) {
                return $locked;
            }

            $legacyReverify = $locked->status === SubscriptionEnquiryStatus::PaymentVerified
                && $locked->verified_amount === null;

            if ($locked->status === SubscriptionEnquiryStatus::PaymentVerified && ! $legacyReverify) {
                return $locked;
            }

            if ($locked->status !== SubscriptionEnquiryStatus::PaymentUnderReview && ! $legacyReverify) {
                throw new BillingException('Payment can only be verified while the enquiry is under payment review.');
            }

            if ($receivedCurrency !== $locked->currency) {
                throw new BillingException('Currency received ('.$receivedCurrency.') does not match the quoted currency ('.$locked->currency.'). Payment was not verified.');
            }

            $comparison = Money::compare($receivedAmount, (string) $locked->quoted_amount);
            if ($comparison !== 0) {
                throw new BillingException(sprintf(
                    '%s: received %s %s but the quote is %s %s. Payment was not verified — resolve the difference with the customer first.',
                    $comparison < 0 ? 'Underpayment' : 'Overpayment',
                    $receivedAmount,
                    $receivedCurrency,
                    $locked->quoted_amount,
                    $locked->currency,
                ));
            }

            $this->assertBankReferenceUnused($bankReference, $locked);

            $from = $locked->status;
            $locked->status = SubscriptionEnquiryStatus::PaymentVerified;
            $locked->payment_verified_at = now()->utc();
            $locked->payment_verified_by_user_id = $admin->id;
            $locked->payment_method = SubscriptionEnquiry::PAYMENT_METHOD_MANUAL_BANK_TRANSFER;
            $locked->payment_reference = $bankReference;
            $locked->verified_amount = $receivedAmount;
            $locked->verified_currency = $receivedCurrency;
            $locked->save();

            $this->recordEvent($locked, $admin, 'payment_verified', $from, $locked->status, $note, [
                'payment_method' => SubscriptionEnquiry::PAYMENT_METHOD_MANUAL_BANK_TRANSFER,
                'verified_amount' => $receivedAmount,
                'verified_currency' => $receivedCurrency,
                'legacy_reverification' => $legacyReverify,
            ]);

            $this->audit->record('billing.subscription_enquiry.payment_verified', $admin, $locked->business, [
                'enquiry_id' => $locked->id,
                'payment_method' => SubscriptionEnquiry::PAYMENT_METHOD_MANUAL_BANK_TRANSFER,
                'verified_amount' => $receivedAmount,
                'verified_currency' => $receivedCurrency,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Activate the paid subscription period for a manually verified enquiry.
     * Idempotent: repeated calls return the already-activated enquiry.
     */
    public function activate(SubscriptionEnquiry $enquiry, User $admin): SubscriptionEnquiry
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($enquiry, $admin): SubscriptionEnquiry {
            $locked = $this->lock($enquiry);

            if ($locked->status === SubscriptionEnquiryStatus::Approved && $locked->billing_subscription_id !== null) {
                return $locked;
            }

            if ($locked->status !== SubscriptionEnquiryStatus::PaymentVerified || $locked->payment_verified_at === null) {
                throw new BillingException('Verify the bank transfer before activating the subscription.');
            }

            $businessId = $locked->business_id ?? $locked->submitted_business_id;
            $business = $businessId !== null ? Business::query()->find($businessId) : null;
            if ($business === null) {
                throw new BillingException('Link this enquiry to the customer business before activating.');
            }

            if (! $business->is_active) {
                throw new BillingException('The linked business is inactive. Reactivate it before provisioning a subscription.');
            }

            if ($locked->plan_code !== $this->plans->activatablePlanCode()) {
                throw new BillingException('The requested plan cannot be provisioned by the current subscription configuration.');
            }

            if ($locked->verified_amount === null || $locked->verified_currency === null) {
                throw new BillingException('Record the verified amount and currency received before activating (re-verify the bank transfer).');
            }

            if ($locked->verified_currency !== $locked->currency
                || Money::compare((string) $locked->verified_amount, (string) $locked->quoted_amount) !== 0
            ) {
                throw new BillingException('The verified amount does not match the quoted amount. Activation was blocked.');
            }

            if ($locked->currency !== $this->pricing->currency()
                || Money::compare((string) $locked->quoted_amount, $this->pricing->amount()) !== 0
            ) {
                throw new BillingException('The quoted price no longer matches the configured subscription price. Resolve the difference before activating.');
            }

            $subscription = $this->subscriptions->activateNextPaidPeriod(
                business: $business,
                idempotencyKey: 'manual_enquiry:'.$locked->id,
                paidAmount: (string) $locked->verified_amount,
                paidCurrency: (string) $locked->verified_currency,
                paymentReference: 'manual_enquiry:'.$locked->reference,
                paymentMethod: SubscriptionEnquiry::PAYMENT_METHOD_MANUAL_BANK_TRANSFER,
                actor: $admin,
                anchorGraceDays: 0,
                metadata: [
                    'subscription_enquiry_id' => $locked->id,
                    'bank_reference' => $locked->payment_reference,
                ],
            );

            $from = $locked->status;
            $locked->business_id = $business->id;
            $locked->status = SubscriptionEnquiryStatus::Approved;
            $locked->activated_at = now()->utc();
            $locked->activated_by_user_id = $admin->id;
            $locked->billing_subscription_id = $subscription->id;
            $locked->save();

            $this->recordEvent($locked, $admin, 'subscription_activated', $from, $locked->status, null, [
                'billing_subscription_id' => $subscription->id,
                'business_id' => $business->id,
            ]);

            $this->audit->record('billing.subscription.manual_activated', $admin, $business, [
                'enquiry_id' => $locked->id,
                'billing_subscription_id' => $subscription->id,
                'payment_method' => SubscriptionEnquiry::PAYMENT_METHOD_MANUAL_BANK_TRANSFER,
                'period_rule' => $subscription->metadata['period_rule'] ?? null,
            ]);

            $this->notifier->manualSubscriptionActivated($locked, $subscription);

            return $locked->refresh();
        });
    }

    private function assertAdmin(User $admin): void
    {
        if (! $admin->isPlatformAdmin()) {
            throw new AccessDeniedHttpException('Only platform administrators can manage subscription enquiries.');
        }
    }

    /**
     * One bank transfer pays once, for any tenant and for either subscriptions or credits.
     */
    private function assertBankReferenceUnused(string $bankReference, SubscriptionEnquiry $enquiry): void
    {
        $other = SubscriptionEnquiry::query()
            ->whereKeyNot($enquiry->id)
            ->whereRaw('upper(payment_reference) = ?', [$bankReference])
            ->value('reference');
        if ($other !== null) {
            throw new BillingException('This bank reference was already used for '.$other.'. Payment was not verified.');
        }

        $usedForCredits = BillingCreditAllocation::query()
            ->where('source', CreditAllocationSource::Purchased->value)
            ->whereRaw('upper(purchase_reference) = ?', [$bankReference])
            ->exists();
        if ($usedForCredits) {
            throw new BillingException('This bank reference was already used to add credits. Payment was not verified.');
        }
    }

    /**
     * Payments of one billing owner. A payment linked to, or submitted from, another
     * owner's business is never included.
     *
     * @return Builder<SubscriptionEnquiry>
     */
    private function ownedBy(BillingOwner $owner): Builder
    {
        $businessIds = Business::query()->where('billing_owner_id', $owner->id)->pluck('id')->all();

        return SubscriptionEnquiry::query()
            ->whereIn('business_id', $businessIds)
            ->where(fn ($q) => $q->whereNull('submitted_business_id')->orWhereIn('submitted_business_id', $businessIds));
    }

    private function fingerprint(string $email, string $planCode): string
    {
        return hash('sha256', $email.'|'.$planCode);
    }

    private function lock(SubscriptionEnquiry $enquiry): SubscriptionEnquiry
    {
        return SubscriptionEnquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createWithUniqueReference(array $attributes): SubscriptionEnquiry
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                // Savepoint: a collision must not abort an enclosing PostgreSQL transaction.
                return DB::transaction(fn (): SubscriptionEnquiry => SubscriptionEnquiry::query()->create($attributes + [
                    'reference' => 'ENQ-'.strtoupper(Str::random(8)),
                ]));
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new BillingException('Could not allocate a unique enquiry reference.');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordEvent(
        SubscriptionEnquiry $enquiry,
        ?User $actor,
        string $type,
        ?SubscriptionEnquiryStatus $from,
        ?SubscriptionEnquiryStatus $to,
        ?string $note = null,
        array $metadata = [],
    ): SubscriptionEnquiryEvent {
        return SubscriptionEnquiryEvent::query()->create([
            'subscription_enquiry_id' => $enquiry->id,
            'actor_user_id' => $actor?->id,
            'event_type' => $type,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'note' => $this->cleanNullable($note, 2000),
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now()->utc(),
        ]);
    }

    private function clean(mixed $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '';

        return mb_substr(trim($value), 0, $max);
    }

    private function cleanNullable(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = $this->clean($value, $max);

        return $clean === '' ? null : $clean;
    }
}
