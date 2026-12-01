<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Models\BusinessBillingPlanAssignment;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Super Admin plan configuration and tenant plan assignment.
 *
 * Plan changes take effect immediately for subsequent usage events.
 * Historical ledger rows retain their rate/allowance snapshots.
 */
class BillingPlanService
{
    public function __construct(
        private readonly BillingPeriodResolver $periods,
    ) {}

    /**
     * @return LengthAwarePaginator<int, BillingPlan>
     */
    public function paginatePlans(?string $search = null, int $perPage = 20): LengthAwarePaginator
    {
        return BillingPlan::query()
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('name', 'like', $term)
                        ->orWhere('code', 'like', $term);
                });
            })
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{
     *     code?: string,
     *     name: string,
     *     is_active?: bool,
     *     billing_period_kind?: string,
     *     billing_unit: string,
     *     included_units: int|string,
     *     extra_unit_rate: mixed,
     *     currency: string,
     *     metadata?: ?array<string, mixed>
     * }  $data
     */
    public function createPlan(array $data): BillingPlan
    {
        $attributes = $this->validatedPlanAttributes($data, creating: true);

        return BillingPlan::query()->create($attributes);
    }

    /**
     * @param  array{
     *     name?: string,
     *     is_active?: bool,
     *     billing_period_kind?: string,
     *     billing_unit?: string,
     *     included_units?: int|string,
     *     extra_unit_rate?: mixed,
     *     currency?: string,
     *     metadata?: ?array<string, mixed>
     * }  $data
     */
    public function updatePlan(BillingPlan $plan, array $data): BillingPlan
    {
        $attributes = $this->validatedPlanAttributes(
            array_merge([
                'code' => $plan->code,
                'name' => $plan->name,
                'is_active' => $plan->is_active,
                'billing_period_kind' => $plan->billing_period_kind->value,
                'billing_unit' => $plan->billing_unit->value,
                'included_units' => $plan->included_units,
                'extra_unit_rate' => $plan->extra_unit_rate,
                'currency' => $plan->currency,
                'metadata' => $plan->metadata,
            ], $data),
            creating: false,
        );

        // Stable code is immutable after create.
        unset($attributes['code']);

        $plan->fill($attributes);
        $plan->save();

        Log::info('billing.plan.updated', [
            'billing_plan_id' => $plan->id,
            'code' => $plan->code,
            'is_active' => $plan->is_active,
        ]);

        return $plan->refresh();
    }

    public function activate(BillingPlan $plan): BillingPlan
    {
        $plan->is_active = true;
        $plan->save();

        return $plan;
    }

    public function deactivate(BillingPlan $plan): BillingPlan
    {
        $plan->is_active = false;
        $plan->save();

        return $plan;
    }

    /**
     * Assign a plan to a business. Mid-period changes take effect immediately
     * for subsequent usage; prior ledger snapshots are not rewritten.
     */
    public function assignPlanToBusiness(
        Business $business,
        BillingPlan $plan,
        ?User $actor = null,
        ?string $notes = null,
        ?DateTimeInterface $effectiveFrom = null,
    ): BusinessBillingPlanAssignment {
        if (! $plan->is_active) {
            throw new BillingException('Cannot assign an inactive billing plan.');
        }

        $effectiveFrom = $effectiveFrom !== null
            ? \Carbon\CarbonImmutable::instance($effectiveFrom)->utc()
            : now()->utc();

        return DB::transaction(function () use ($business, $plan, $actor, $notes, $effectiveFrom) {
            $open = BusinessBillingPlanAssignment::query()
                ->where('business_id', $business->id)
                ->whereNull('effective_until')
                ->lockForUpdate()
                ->get();

            foreach ($open as $assignment) {
                if ((int) $assignment->billing_plan_id === (int) $plan->id
                    && $assignment->effective_from->lte($effectiveFrom)
                ) {
                    return $assignment;
                }

                $assignment->effective_until = $effectiveFrom;
                $assignment->save();
            }

            return BusinessBillingPlanAssignment::query()->create([
                'business_id' => $business->id,
                'billing_plan_id' => $plan->id,
                'effective_from' => $effectiveFrom,
                'effective_until' => null,
                'assigned_by_user_id' => $actor?->id,
                'notes' => $this->nullableTrim($notes),
            ]);
        });
    }

    public function currentAssignment(Business $business, ?DateTimeInterface $moment = null): ?BusinessBillingPlanAssignment
    {
        $moment = $moment !== null
            ? \Carbon\CarbonImmutable::instance($moment)->utc()
            : now()->utc();

        return BusinessBillingPlanAssignment::query()
            ->with('plan')
            ->where('business_id', $business->id)
            ->where('effective_from', '<=', $moment)
            ->where(function ($query) use ($moment) {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $moment);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public function currentActivePlan(Business $business, ?DateTimeInterface $moment = null): ?BillingPlan
    {
        $assignment = $this->currentAssignment($business, $moment);

        if ($assignment === null || $assignment->plan === null) {
            return null;
        }

        return $assignment->plan->is_active ? $assignment->plan : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validatedPlanAttributes(array $data, bool $creating): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Plan name is required.');
        }

        $code = $creating
            ? $this->normalizeCode((string) ($data['code'] ?? Str::slug($name, '_')))
            : (string) ($data['code'] ?? '');

        if ($creating && $code === '') {
            throw new InvalidArgumentException('Plan code is required.');
        }

        if ($creating && BillingPlan::query()->where('code', $code)->exists()) {
            throw new InvalidArgumentException('Plan code must be unique.');
        }

        $unit = BillingUnit::tryFrom((string) ($data['billing_unit'] ?? ''));
        if ($unit === null) {
            throw new InvalidArgumentException('Billing unit is invalid or unsupported.');
        }

        $periodKind = BillingPeriodKind::tryFrom(
            (string) ($data['billing_period_kind'] ?? BillingPeriodKind::CalendarMonth->value)
        );
        if ($periodKind === null) {
            throw new InvalidArgumentException('Billing period kind is invalid.');
        }

        $included = $data['included_units'] ?? null;
        if (! is_numeric($included) || (int) $included != $included || (int) $included < 0) {
            throw new InvalidArgumentException('Included units must be a non-negative integer.');
        }

        $rate = Money::of($data['extra_unit_rate'] ?? null, 'Extra usage rate');

        $currency = strtoupper(trim((string) ($data['currency'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('Currency must be an explicit 3-letter code (e.g. LKR).');
        }

        return [
            'code' => $code,
            'name' => $name,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'billing_period_kind' => $periodKind->value,
            'billing_unit' => $unit->value,
            'included_units' => (int) $included,
            'extra_unit_rate' => $rate,
            'currency' => $currency,
            'metadata' => is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
        ];
    }

    private function normalizeCode(string $code): string
    {
        $normalized = strtolower(trim($code));
        $normalized = preg_replace('/[^a-z0-9_\-]+/', '_', $normalized) ?? '';

        return trim($normalized, '_-');
    }

    private function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
