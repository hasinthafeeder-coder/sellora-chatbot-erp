<?php

namespace App\Domain\Orders\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Support\Money;

/**
 * Resolves a snapshotted delivery fee without inventing amounts.
 *
 * Q2 decision:
 * - Explicit staff/input amount wins when provided (including 0.00).
 * - Otherwise use tenant-configured business_knowledge.delivery_fee_amount when set.
 * - Otherwise leave null (unknown) — never invent a fee.
 */
class DeliveryFeeResolver
{
    public function __construct(
        private readonly BusinessKnowledgeService $knowledge,
    ) {}

    /**
     * @param  array{delivery_fee_amount?: mixed}  $input
     */
    public function resolveForCreate(Business $business, array $input): ?string
    {
        if (array_key_exists('delivery_fee_amount', $input) && $input['delivery_fee_amount'] !== null && $input['delivery_fee_amount'] !== '') {
            return Money::of($input['delivery_fee_amount'], 'Delivery fee');
        }

        $record = $this->knowledge->findForBusiness($business);

        if ($record?->delivery_fee_amount !== null && $record->delivery_fee_amount !== '') {
            return Money::of($record->delivery_fee_amount, 'Delivery fee');
        }

        return null;
    }

    /**
     * Staff draft create may require an explicit decision when configuration is ambiguous.
     *
     * @param  array{delivery_fee_amount?: mixed}  $input
     */
    public function requireExplicitOrConfigured(Business $business, array $input): ?string
    {
        $resolved = $this->resolveForCreate($business, $input);

        if ($resolved !== null) {
            return $resolved;
        }

        if (array_key_exists('delivery_fee_amount', $input) && ($input['delivery_fee_amount'] === null || $input['delivery_fee_amount'] === '')) {
            // Explicit null/empty after key presence is treated as unknown — still not invented.
            return null;
        }

        // No configured fee and no explicit amount: leave unknown for proposals;
        // staff drafts should pass an explicit amount (including 0.00) when they care.
        return null;
    }

    public function assertNonNegativeMoney(mixed $value, string $label = 'Delivery fee'): string
    {
        try {
            return Money::of($value, $label);
        } catch (\InvalidArgumentException $exception) {
            throw new OrderException($exception->getMessage(), previous: $exception);
        }
    }
}
