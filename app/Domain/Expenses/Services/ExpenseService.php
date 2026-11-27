<?php

namespace App\Domain\Expenses\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Business-owned expense recording. Profit aggregation is out of scope (Task 34).
 *
 * Controllers must not invent approval, reimbursement, tax, or payment workflows.
 */
class ExpenseService
{
    /**
     * @return LengthAwarePaginator<int, Expense>
     */
    public function paginateForBusiness(Business $business, ?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        return Expense::query()
            ->where('business_id', $business->id)
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where('description', 'like', $term);
            })
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{
     *     description: string,
     *     amount: mixed,
     *     occurred_on: string,
     *     is_active?: bool,
     *     user?: ?User,
     * }  $attributes
     */
    public function create(Business $business, array $attributes): Expense
    {
        $description = $this->normalizeDescription($attributes['description'] ?? null);
        $amount = $this->normalizePositiveAmount($attributes['amount'] ?? null);
        $occurredOn = $this->normalizeOccurredOn($attributes['occurred_on'] ?? null);

        return Expense::query()->create([
            'business_id' => $business->id,
            'created_by_user_id' => $attributes['user']?->id ?? null,
            'description' => $description,
            'amount' => $amount,
            'currency' => $business->currency ?: 'LKR',
            'occurred_on' => $occurredOn,
            'is_active' => (bool) ($attributes['is_active'] ?? true),
        ]);
    }

    /**
     * @param  array{
     *     description?: string,
     *     amount?: mixed,
     *     occurred_on?: string,
     *     is_active?: bool,
     * }  $attributes
     */
    public function update(Expense $expense, array $attributes): Expense
    {
        if ($expense->business_id === null) {
            throw new InvalidArgumentException('Expense must belong to a business.');
        }

        if (array_key_exists('description', $attributes)) {
            $expense->description = $this->normalizeDescription($attributes['description']);
        }

        if (array_key_exists('amount', $attributes)) {
            $expense->amount = $this->normalizePositiveAmount($attributes['amount']);
        }

        if (array_key_exists('occurred_on', $attributes)) {
            $expense->occurred_on = $this->normalizeOccurredOn($attributes['occurred_on']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $expense->is_active = (bool) $attributes['is_active'];
        }

        $expense->save();

        return $expense->refresh();
    }

    /**
     * Soft-deactivate an expense. Does not hard-delete the historical record.
     */
    public function deactivate(Expense $expense): Expense
    {
        return DB::transaction(function () use ($expense): Expense {
            $expense->is_active = false;
            $expense->save();

            return $expense->refresh();
        });
    }

    public function belongsToBusiness(Expense $expense, Business $business): bool
    {
        return (int) $expense->business_id === (int) $business->id;
    }

    private function normalizeDescription(mixed $description): string
    {
        $normalized = trim((string) $description);

        if ($normalized === '') {
            throw new InvalidArgumentException('Expense description is required.');
        }

        return $normalized;
    }

    private function normalizePositiveAmount(mixed $amount): string
    {
        $normalized = Money::of($amount, 'Expense amount');

        try {
            if (BigDecimal::of($normalized)->isZero()) {
                throw new InvalidArgumentException('Expense amount must be greater than zero.');
            }
        } catch (MathException) {
            throw new InvalidArgumentException('Expense amount must be a valid amount.');
        }

        return $normalized;
    }

    private function normalizeOccurredOn(mixed $occurredOn): string
    {
        $normalized = trim((string) $occurredOn);

        if ($normalized === '') {
            throw new InvalidArgumentException('Expense date is required.');
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $normalized)) {
            throw new InvalidArgumentException('Expense date must be a valid calendar date.');
        }

        [$year, $month, $day] = array_map('intval', explode('-', $normalized));

        if (! checkdate($month, $day, $year)) {
            throw new InvalidArgumentException('Expense date must be a valid calendar date.');
        }

        return $normalized;
    }
}
