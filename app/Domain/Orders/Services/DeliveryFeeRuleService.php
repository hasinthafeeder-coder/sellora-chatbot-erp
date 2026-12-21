<?php

namespace App\Domain\Orders\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\DeliveryFeeRule;
use App\Domain\Orders\Support\Money;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class DeliveryFeeRuleService
{
    private const MATCH_TYPES = ['islandwide', 'district', 'city', 'postal'];

    /**
     * @return Collection<int, DeliveryFeeRule>
     */
    public function listForBusiness(Business $business): Collection
    {
        return DeliveryFeeRule::query()
            ->where('business_id', $business->id)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array{
     *     match_type: string,
     *     match_value?: ?string,
     *     fee_amount: mixed,
     *     priority?: int,
     *     is_active?: bool
     * }  $input
     */
    public function create(Business $business, array $input): DeliveryFeeRule
    {
        $matchType = strtolower(trim((string) ($input['match_type'] ?? '')));
        if (! in_array($matchType, self::MATCH_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported delivery fee match type.');
        }

        $matchValue = $this->normalizeMatchValue($matchType, $input['match_value'] ?? null);
        $fee = Money::of($input['fee_amount'] ?? null, 'Delivery fee');
        $priority = (int) ($input['priority'] ?? 100);

        return DeliveryFeeRule::query()->create([
            'business_id' => $business->id,
            'match_type' => $matchType,
            'match_value' => $matchValue,
            'fee_amount' => $fee,
            'priority' => max(1, min(1000, $priority)),
            'is_active' => (bool) ($input['is_active'] ?? true),
        ]);
    }

    public function deactivate(Business $business, DeliveryFeeRule $rule): DeliveryFeeRule
    {
        if ((int) $rule->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Delivery fee rule does not belong to this business.');
        }

        $rule->is_active = false;
        $rule->save();

        return $rule->refresh();
    }

    /**
     * Resolve the best matching active rule for a delivery location.
     *
     * Explicit staff/input amounts still win in DeliveryFeeResolver.
     */
    public function resolveAmount(
        Business $business,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $district = null,
    ): ?string {
        $rules = DeliveryFeeRule::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $candidates = [
            'postal' => $this->normalizeLoose($postalCode),
            'city' => $this->normalizeLoose($city),
            'district' => $this->normalizeLoose($district),
        ];

        foreach ($rules as $rule) {
            if ($rule->match_type === 'islandwide') {
                return Money::of($rule->fee_amount, 'Delivery fee');
            }

            $needle = $candidates[$rule->match_type] ?? null;
            $haystack = $this->normalizeLoose($rule->match_value);
            if ($needle !== null && $haystack !== null && $needle === $haystack) {
                return Money::of($rule->fee_amount, 'Delivery fee');
            }
        }

        return null;
    }

    private function normalizeMatchValue(string $matchType, mixed $value): ?string
    {
        if ($matchType === 'islandwide') {
            return null;
        }

        $normalized = $this->normalizeLoose(is_string($value) ? $value : null);
        if ($normalized === null) {
            throw new InvalidArgumentException('Match value is required for '.$matchType.' delivery fee rules.');
        }

        return $normalized;
    }

    private function normalizeLoose(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = mb_strtolower(trim($value));

        return $trimmed === '' ? null : $trimmed;
    }
}
