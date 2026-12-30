<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Enums\CreditLedgerEntryType;
use App\Domain\Billing\Enums\CreditReservationStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingCreditLedgerEntry;
use App\Domain\Billing\Models\BillingCreditReservation;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Authoritative credit balance, earliest-expiry-first consumption, reservations.
 */
class CreditAccountService
{
    public function __construct(
        private readonly BillingOwnerService $billingOwners,
    ) {}

    /**
     * @return array{
     *     currency: string,
     *     total_allocated: string,
     *     used: string,
     *     remaining: string,
     *     total_available: string,
     *     spendable: string,
     *     reserved: string,
     *     expired: string,
     *     welcome_remaining: string,
     *     renewal_remaining: string,
     *     purchased_remaining: string,
     *     expiring: list<array{allocation_id: int, source: string, remaining: string, expires_at: string}>,
     *     eligibility_blocks_spend: bool
     * }
     */
    public function balance(
        Business $business,
        bool $subscriptionEligible = true,
        ?DateTimeInterface $at = null,
    ): array {
        $at = CarbonImmutable::instance($at ?? now())->utc();
        $owner = $this->billingOwners->resolveForBusiness($business);

        $allocations = BillingCreditAllocation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('is_restricted', false)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->get();

        $totalAllocated = Money::zero();
        $drawnDown = Money::zero(); // original − remaining (includes open reservation holds)
        $spendableRemaining = Money::zero();
        $welcome = Money::zero();
        $renewal = Money::zero();
        $purchased = Money::zero();
        $expired = Money::zero();
        $expiring = [];

        foreach ($allocations as $allocation) {
            $original = Money::of($allocation->original_amount, 'Allocated credits');
            $remaining = Money::of($allocation->remaining_amount, 'Remaining credits');
            $totalAllocated = Money::add($totalAllocated, $original);
            $drawnDown = Money::add($drawnDown, Money::subtract($original, $remaining));

            $isExpired = CarbonImmutable::instance($allocation->expires_at)->lessThanOrEqualTo($at);

            if ($isExpired) {
                if (Money::compare($remaining, Money::zero()) > 0) {
                    $expired = Money::add($expired, $remaining);
                }

                continue;
            }

            $spendableRemaining = Money::add($spendableRemaining, $remaining);

            if ($allocation->source === CreditAllocationSource::Welcome) {
                $welcome = Money::add($welcome, $remaining);
            } elseif ($allocation->source === CreditAllocationSource::Renewal) {
                $renewal = Money::add($renewal, $remaining);
            } elseif ($allocation->source === CreditAllocationSource::Purchased) {
                $purchased = Money::add($purchased, $remaining);
            }

            if (Money::compare($remaining, Money::zero()) > 0) {
                $expiring[] = [
                    'allocation_id' => (int) $allocation->id,
                    'source' => $allocation->source->value,
                    'remaining' => $remaining,
                    'expires_at' => CarbonImmutable::instance($allocation->expires_at)->toIso8601String(),
                ];
            }
        }

        $reserved = $this->outstandingReservedTotal($business, $owner);

        // remaining_amount is reduced for both open reservations and settled debits.
        // Settled usage = drawn_down − open_reservations. Reservations are NOT used.
        $used = Money::subtract($drawnDown, $reserved);
        if (Money::compare($used, Money::zero()) < 0) {
            $used = Money::zero();
        }

        // Unexpired remaining already excludes reserved holds → spendable when eligible.
        $spendable = $subscriptionEligible ? $spendableRemaining : Money::zero();
        $totalAvailable = Money::add($spendableRemaining, $reserved);

        return [
            'currency' => 'LKR',
            'total_allocated' => $totalAllocated,
            'used' => $used,
            'remaining' => $spendable,
            'total_available' => $totalAvailable,
            'spendable' => $spendable,
            'reserved' => $reserved,
            'expired' => $expired,
            'welcome_remaining' => $welcome,
            'renewal_remaining' => $renewal,
            'purchased_remaining' => $purchased,
            'expiring' => $expiring,
            'eligibility_blocks_spend' => ! $subscriptionEligible,
        ];
    }

    public function outstandingReservedTotal(Business $business, ?BillingOwner $owner = null): string
    {
        $owner ??= $this->billingOwners->resolveForBusiness($business);

        $rows = BillingCreditReservation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('status', CreditReservationStatus::Reserved->value)
            ->get(['reserved_amount', 'settled_amount', 'released_amount']);

        $total = Money::zero();
        foreach ($rows as $row) {
            $open = BigDecimal::of((string) $row->reserved_amount)
                ->minus((string) $row->settled_amount)
                ->minus((string) $row->released_amount)
                ->toScale(Money::SCALE, RoundingMode::HalfUp);
            if ($open->isPositive()) {
                $total = Money::add($total, (string) $open);
            }
        }

        return $total;
    }

    /**
     * Atomically reserve credits earliest-expiry-first.
     */
    public function reserve(
        Business $business,
        string $amount,
        string $idempotencyKey,
        ?string $provider = null,
        ?string $model = null,
        ?string $modality = null,
        array $metadata = [],
    ): BillingCreditReservation {
        $amount = Money::of($amount, 'Reservation amount');
        if (Money::compare($amount, Money::zero()) <= 0) {
            throw new InvalidArgumentException('Reservation amount must be greater than zero.');
        }

        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Reservation idempotency key is required.');
        }

        $existing = BillingCreditReservation::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use (
                $business,
                $amount,
                $idempotencyKey,
                $provider,
                $model,
                $modality,
                $metadata,
            ): BillingCreditReservation {
                $existing = BillingCreditReservation::query()
                    ->where('business_id', $business->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }

                $owner = $this->billingOwners->resolveForBusiness($business);
                $this->billingOwners->lockForUpdate($owner);

                $at = CarbonImmutable::now()->utc();
                $allocations = $this->eligibleAllocationsQuery($business, $owner, $at)->lockForUpdate()->get();
                $holds = $this->takeFromAllocations($allocations, $amount);

                if ($holds === null) {
                    throw new BillingException('Insufficient spendable credits to reserve.');
                }

                $reservation = BillingCreditReservation::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'idempotency_key' => $idempotencyKey,
                    'reserved_amount' => $amount,
                    'settled_amount' => Money::zero(),
                    'released_amount' => Money::zero(),
                    'currency' => 'LKR',
                    'status' => CreditReservationStatus::Reserved,
                    'provider' => $provider,
                    'model' => $model,
                    'modality' => $modality,
                    'reserved_at' => $at,
                    'expires_at' => $at->addMinutes(30),
                    'allocation_holds' => $holds,
                    'metadata' => $metadata,
                ]);

                foreach ($holds as $hold) {
                    BillingCreditLedgerEntry::query()->create([
                        'business_id' => $business->id,
                        'billing_owner_id' => $owner->id,
                        'entry_type' => CreditLedgerEntryType::Reservation,
                        'amount' => Money::of($hold['amount'], 'Hold amount'),
                        'currency' => 'LKR',
                        'allocation_id' => $hold['allocation_id'],
                        'reservation_id' => $reservation->id,
                        'idempotency_key' => 'reserve:'.$idempotencyKey.':'.$hold['allocation_id'],
                        'reason' => 'Credit reservation hold',
                        'actor_user_id' => null,
                        'metadata' => ['hold' => true],
                        'occurred_at' => $at,
                    ]);
                }

                return $reservation;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = BillingCreditReservation::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Credit reservation unique constraint violated but row was not found.');
        }
    }

    /**
     * Hold more credits for a call that cost more than its reservation. Takes at most what
     * the pool still has, so the balance never goes negative; may therefore add less than asked.
     */
    public function extendReservation(
        Business $business,
        BillingCreditReservation $reservation,
        string $additionalAmount,
    ): BillingCreditReservation {
        if ((int) $reservation->business_id !== (int) $business->id) {
            throw new BillingException('Reservation does not belong to this business.');
        }

        $additionalAmount = Money::of($additionalAmount, 'Additional reservation amount');

        return DB::transaction(function () use ($business, $reservation, $additionalAmount): BillingCreditReservation {
            $owner = $this->billingOwners->resolveForBusiness($business);
            $this->billingOwners->lockForUpdate($owner);

            $locked = BillingCreditReservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== CreditReservationStatus::Reserved) {
                return $locked;
            }

            $at = CarbonImmutable::now()->utc();
            $allocations = $this->eligibleAllocationsQuery($business, $owner, $at)->lockForUpdate()->get();
            $available = $allocations->reduce(
                fn (string $sum, BillingCreditAllocation $row): string => Money::add($sum, (string) $row->remaining_amount),
                Money::zero(),
            );
            $take = Money::compare($available, $additionalAmount) < 0 ? $available : $additionalAmount;
            if (Money::compare($take, Money::zero()) <= 0) {
                return $locked;
            }

            // One hold per allocation: settlement ledger keys are unique per allocation.
            $holds = collect($locked->allocation_holds ?? [])->keyBy('allocation_id')->all();
            foreach ($this->takeFromAllocations($allocations, $take) ?? [] as $hold) {
                $id = $hold['allocation_id'];
                $holds[$id] = [
                    'allocation_id' => $id,
                    'amount' => Money::add((string) ($holds[$id]['amount'] ?? Money::zero()), $hold['amount']),
                ];

                BillingCreditLedgerEntry::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'entry_type' => CreditLedgerEntryType::Reservation,
                    'amount' => $hold['amount'],
                    'currency' => 'LKR',
                    'allocation_id' => $id,
                    'reservation_id' => $locked->id,
                    'idempotency_key' => 'extend:'.$locked->id.':'.$locked->reserved_amount.':'.$id,
                    'reason' => 'Credit reservation extended to measured cost',
                    'actor_user_id' => null,
                    'metadata' => ['hold' => true],
                    'occurred_at' => $at,
                ]);
            }

            $locked->allocation_holds = array_values($holds);
            $locked->reserved_amount = Money::add((string) $locked->reserved_amount, $take);
            $locked->save();

            return $locked;
        });
    }

    /**
     * Settle a reservation for the final customer debit; release unused remainder.
     * Debits never exceed reserved amount and never create a negative balance.
     */
    public function settle(
        Business $business,
        BillingCreditReservation $reservation,
        string $finalDebitAmount,
        string $settlementIdempotencyKey,
    ): BillingCreditReservation {
        if ((int) $reservation->business_id !== (int) $business->id) {
            throw new BillingException('Reservation does not belong to this business.');
        }

        $finalDebitAmount = Money::of($finalDebitAmount, 'Settlement debit');
        $settlementIdempotencyKey = trim($settlementIdempotencyKey);
        if ($settlementIdempotencyKey === '') {
            throw new InvalidArgumentException('Settlement idempotency key is required.');
        }

        return DB::transaction(function () use (
            $business,
            $reservation,
            $finalDebitAmount,
            $settlementIdempotencyKey,
        ): BillingCreditReservation {
            // Owner first, like reserve(): one lock order prevents deadlocks between chats.
            $owner = $this->billingOwners->resolveForBusiness($business);
            $this->billingOwners->lockForUpdate($owner);

            $locked = BillingCreditReservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== CreditReservationStatus::Reserved) {
                return $locked;
            }

            if (Money::compare($finalDebitAmount, (string) $locked->reserved_amount) > 0) {
                throw new BillingException('Settlement debit cannot exceed reserved amount.');
            }

            $at = CarbonImmutable::now()->utc();
            $holds = collect($locked->allocation_holds ?? []);
            $remainingToDebit = BigDecimal::of($finalDebitAmount);
            $settledHolds = [];

            foreach ($holds as $hold) {
                if ($remainingToDebit->isZero() || $remainingToDebit->isNegative()) {
                    // Release unused hold back to allocation.
                    $this->releaseHoldAmount(
                        business: $business,
                        owner: $owner,
                        allocationId: (int) $hold['allocation_id'],
                        amount: Money::of($hold['amount'], 'Release amount'),
                        reservation: $locked,
                        idempotencySuffix: 'unused:'.$hold['allocation_id'],
                        at: $at,
                    );
                    continue;
                }

                $holdAmount = BigDecimal::of((string) $hold['amount']);
                $debitFromHold = $holdAmount->isLessThanOrEqualTo($remainingToDebit)
                    ? $holdAmount
                    : $remainingToDebit;
                $releaseFromHold = $holdAmount->minus($debitFromHold);

                if ($debitFromHold->isPositive()) {
                    $debitStr = (string) $debitFromHold->toScale(Money::SCALE, RoundingMode::HalfUp);
                    BillingCreditLedgerEntry::query()->create([
                        'business_id' => $business->id,
                        'billing_owner_id' => $owner->id,
                        'entry_type' => CreditLedgerEntryType::Debit,
                        'amount' => $debitStr,
                        'currency' => 'LKR',
                        'allocation_id' => (int) $hold['allocation_id'],
                        'reservation_id' => $locked->id,
                        'idempotency_key' => $settlementIdempotencyKey.':debit:'.$hold['allocation_id'],
                        'reason' => 'AI credit debit settlement',
                        'actor_user_id' => null,
                        'metadata' => null,
                        'occurred_at' => $at,
                    ]);
                    // remaining_amount already reduced at reservation time.
                    $settledHolds[] = [
                        'allocation_id' => (int) $hold['allocation_id'],
                        'amount' => $debitStr,
                    ];
                    $remainingToDebit = $remainingToDebit->minus($debitFromHold);
                }

                if ($releaseFromHold->isPositive()) {
                    $this->releaseHoldAmount(
                        business: $business,
                        owner: $owner,
                        allocationId: (int) $hold['allocation_id'],
                        amount: (string) $releaseFromHold->toScale(Money::SCALE, RoundingMode::HalfUp),
                        reservation: $locked,
                        idempotencySuffix: 'partial:'.$hold['allocation_id'],
                        at: $at,
                    );
                }
            }

            $released = Money::subtract((string) $locked->reserved_amount, $finalDebitAmount);
            if (Money::compare($released, Money::zero()) < 0) {
                $released = Money::zero();
            }

            $locked->settled_amount = $finalDebitAmount;
            $locked->released_amount = $released;
            $locked->status = CreditReservationStatus::Settled;
            $locked->settled_at = $at;
            $locked->released_at = Money::compare($released, Money::zero()) > 0 ? $at : null;
            $meta = $locked->metadata ?? [];
            $meta['settlement_holds'] = $settledHolds;
            $locked->metadata = $meta;
            $locked->save();

            BillingCreditLedgerEntry::query()->create([
                'business_id' => $business->id,
                'billing_owner_id' => $owner->id,
                'entry_type' => CreditLedgerEntryType::Settlement,
                'amount' => $finalDebitAmount,
                'currency' => 'LKR',
                'allocation_id' => null,
                'reservation_id' => $locked->id,
                'idempotency_key' => $settlementIdempotencyKey.':settlement',
                'reason' => 'Reservation settled',
                'actor_user_id' => null,
                'metadata' => ['released_amount' => $released],
                'occurred_at' => $at,
            ]);

            return $locked->fresh();
        });
    }

    public function releaseAll(
        Business $business,
        BillingCreditReservation $reservation,
        string $releaseIdempotencyKey,
        ?string $reason = null,
    ): BillingCreditReservation {
        if ((int) $reservation->business_id !== (int) $business->id) {
            throw new BillingException('Reservation does not belong to this business.');
        }

        $releaseIdempotencyKey = trim($releaseIdempotencyKey);
        if ($releaseIdempotencyKey === '') {
            throw new InvalidArgumentException('Release idempotency key is required.');
        }

        return DB::transaction(function () use (
            $business,
            $reservation,
            $releaseIdempotencyKey,
            $reason,
        ): BillingCreditReservation {
            // Owner first, like reserve(): one lock order prevents deadlocks between chats.
            $owner = $this->billingOwners->resolveForBusiness($business);
            $this->billingOwners->lockForUpdate($owner);

            $locked = BillingCreditReservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== CreditReservationStatus::Reserved) {
                return $locked;
            }

            $at = CarbonImmutable::now()->utc();
            foreach ($locked->allocation_holds ?? [] as $hold) {
                $this->releaseHoldAmount(
                    business: $business,
                    owner: $owner,
                    allocationId: (int) $hold['allocation_id'],
                    amount: Money::of($hold['amount'], 'Release amount'),
                    reservation: $locked,
                    idempotencySuffix: 'full:'.$hold['allocation_id'],
                    at: $at,
                    idempotencyPrefix: $releaseIdempotencyKey,
                );
            }

            $locked->released_amount = (string) $locked->reserved_amount;
            $locked->settled_amount = Money::zero();
            $locked->status = CreditReservationStatus::Released;
            $locked->released_at = $at;
            $locked->save();

            BillingCreditLedgerEntry::query()->create([
                'business_id' => $business->id,
                'billing_owner_id' => $owner->id,
                'entry_type' => CreditLedgerEntryType::Release,
                'amount' => (string) $locked->reserved_amount,
                'currency' => 'LKR',
                'allocation_id' => null,
                'reservation_id' => $locked->id,
                'idempotency_key' => $releaseIdempotencyKey.':release',
                'reason' => $reason ?? 'Reservation released',
                'actor_user_id' => null,
                'metadata' => null,
                'occurred_at' => $at,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Release holds of reservations abandoned past expires_at + grace (e.g. a worker
     * crashed between reserve and settle). Safe to run repeatedly: each reservation
     * is re-checked under lock and only an open Reserved row is expired.
     *
     * @return int Number of reservations expired by this run.
     */
    public function expireStaleReservations(
        ?DateTimeInterface $now = null,
        ?int $graceMinutes = null,
        int $limit = 500,
    ): int {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $graceMinutes ??= max(0, (int) config('sellora.billing.reservation_expiry_grace_minutes', 30));
        $cutoff = $now->subMinutes($graceMinutes);

        $candidateIds = BillingCreditReservation::query()
            ->where('status', CreditReservationStatus::Reserved->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->pluck('id');

        $expired = 0;
        foreach ($candidateIds as $reservationId) {
            if ($this->expireReservation((int) $reservationId, $cutoff, $now)) {
                $expired++;
            }
        }

        return $expired;
    }

    private function expireReservation(int $reservationId, CarbonImmutable $cutoff, CarbonImmutable $now): bool
    {
        $business = Business::query()->find(
            BillingCreditReservation::query()->whereKey($reservationId)->value('business_id')
        );
        if ($business === null) {
            return false;
        }

        return DB::transaction(function () use ($reservationId, $cutoff, $now, $business): bool {
            $owner = $this->billingOwners->resolveForBusiness($business);
            $this->billingOwners->lockForUpdate($owner);

            $locked = BillingCreditReservation::query()
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->first();

            if ($locked === null
                || $locked->status !== CreditReservationStatus::Reserved
                || $locked->expires_at === null
                || CarbonImmutable::instance($locked->expires_at)->utc()->greaterThan($cutoff)
            ) {
                return false;
            }

            foreach ($locked->allocation_holds ?? [] as $hold) {
                $this->releaseHoldAmount(
                    business: $business,
                    owner: $owner,
                    allocationId: (int) $hold['allocation_id'],
                    amount: Money::of($hold['amount'], 'Release amount'),
                    reservation: $locked,
                    idempotencySuffix: 'stale:'.$hold['allocation_id'],
                    at: $now,
                    idempotencyPrefix: 'expire',
                );
            }

            $locked->released_amount = (string) $locked->reserved_amount;
            $locked->settled_amount = Money::zero();
            $locked->status = CreditReservationStatus::Expired;
            $locked->released_at = $now;
            $meta = $locked->metadata ?? [];
            $meta['expired_by'] = 'stale_reservation_cleanup';
            $locked->metadata = $meta;
            $locked->save();

            BillingCreditLedgerEntry::query()->create([
                'business_id' => $business->id,
                'billing_owner_id' => $owner->id,
                'entry_type' => CreditLedgerEntryType::Release,
                'amount' => (string) $locked->reserved_amount,
                'currency' => 'LKR',
                'allocation_id' => null,
                'reservation_id' => $locked->id,
                'idempotency_key' => 'expire:'.$locked->id.':release',
                'reason' => 'Stale reservation expired',
                'actor_user_id' => null,
                'metadata' => null,
                'occurred_at' => $now,
            ]);

            return true;
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<BillingCreditAllocation>
     */
    private function eligibleAllocationsQuery(
        Business $business,
        BillingOwner $owner,
        CarbonImmutable $at,
    ) {
        return BillingCreditAllocation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('is_restricted', false)
            ->where('expires_at', '>', $at)
            ->where('remaining_amount', '>', 0)
            ->orderBy('expires_at')
            ->orderBy('id'); // equal-expiry tie-break
    }

    /**
     * @param  Collection<int, BillingCreditAllocation>  $allocations
     * @return list<array{allocation_id: int, amount: string}>|null
     */
    private function takeFromAllocations(Collection $allocations, string $amount): ?array
    {
        $needed = BigDecimal::of($amount);
        $holds = [];

        foreach ($allocations as $allocation) {
            if ($needed->isZero() || $needed->isNegative()) {
                break;
            }

            $available = BigDecimal::of((string) $allocation->remaining_amount);
            if (! $available->isPositive()) {
                continue;
            }

            $take = $available->isLessThanOrEqualTo($needed) ? $available : $needed;
            $takeStr = (string) $take->toScale(Money::SCALE, RoundingMode::HalfUp);
            $newRemaining = (string) $available->minus($take)->toScale(Money::SCALE, RoundingMode::HalfUp);

            $allocation->remaining_amount = $newRemaining;
            $allocation->save();

            $holds[] = [
                'allocation_id' => (int) $allocation->id,
                'amount' => $takeStr,
            ];
            $needed = $needed->minus($take);
        }

        if ($needed->isPositive()) {
            // Roll back by throwing — outer transaction will abort.
            return null;
        }

        return $holds;
    }

    private function releaseHoldAmount(
        Business $business,
        BillingOwner $owner,
        int $allocationId,
        string $amount,
        BillingCreditReservation $reservation,
        string $idempotencySuffix,
        CarbonImmutable $at,
        string $idempotencyPrefix = 'release',
    ): void {
        $allocation = BillingCreditAllocation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->whereKey($allocationId)
            ->lockForUpdate()
            ->first();

        if ($allocation === null) {
            return;
        }

        $amount = Money::of($amount, 'Release amount');
        $newRemaining = Money::add((string) $allocation->remaining_amount, $amount);
        // Never exceed original amount (defense in depth).
        if (Money::compare($newRemaining, (string) $allocation->original_amount) > 0) {
            $newRemaining = Money::of($allocation->original_amount, 'Original amount');
        }

        $allocation->remaining_amount = $newRemaining;
        $allocation->save();

        BillingCreditLedgerEntry::query()->create([
            'business_id' => $business->id,
            'billing_owner_id' => $owner->id,
            'entry_type' => CreditLedgerEntryType::Release,
            'amount' => $amount,
            'currency' => 'LKR',
            'allocation_id' => $allocation->id,
            'reservation_id' => $reservation->id,
            'idempotency_key' => $idempotencyPrefix.':'.$reservation->id.':'.$idempotencySuffix,
            'reason' => 'Release reserved credits',
            'actor_user_id' => null,
            'metadata' => null,
            'occurred_at' => $at,
        ]);
    }
}
