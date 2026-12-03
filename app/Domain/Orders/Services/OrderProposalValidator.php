<?php

namespace App\Domain\Orders\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Data\OrderProposalValidationResult;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Support\Money;
use App\Domain\Orders\Support\OrderLineResolver;

/**
 * Validates AI/channel order proposals against application catalog data.
 *
 * Safety rule: the AI never writes arbitrary database records.
 * Flow: proposal → validation → (optional) OrderService proposed draft.
 *
 * Validation success is not a confirmed sale. Stock, payment, COGS, and
 * confirmation remain outside this boundary (SELLORA_BUSINESS_RULES_V1 §20–§22, §32).
 */
class OrderProposalValidator
{
    public function __construct(
        private readonly OrderLineResolver $lines,
    ) {}

    /**
     * Validate an untrusted structured proposal for the given business.
     *
     * Business ownership comes from the caller’s resolved BusinessContext —
     * any proposal-supplied business_id is rejected, never used for auth.
     *
     * @param  array<string, mixed>  $proposal
     */
    public function validate(Business $business, array $proposal): OrderProposalValidationResult
    {
        $errors = [];

        if (array_key_exists('business_id', $proposal) && $proposal['business_id'] !== null && $proposal['business_id'] !== '') {
            $errors[] = 'Proposal must not supply a business_id; business context is resolved server-side.';
        }

        if (array_key_exists('status', $proposal) && $proposal['status'] !== null && $proposal['status'] !== '') {
            $errors[] = 'Proposal must not supply order status.';
        }

        $rawItems = $proposal['items'] ?? null;

        if (! is_array($rawItems) || $rawItems === []) {
            $errors[] = 'At least one order item is required.';
        }

        if ($errors !== []) {
            return OrderProposalValidationResult::invalid($errors, $proposal);
        }

        /** @var list<array{product_variant_id?: mixed, quantity?: mixed}> $rawItems */
        try {
            // REQ-NEG: negotiated prices are validated server-side against the
            // variant's effective minimum selling price during line resolution.
            $resolved = $this->lines->resolve(
                $business,
                $this->withNegotiationCandidates($rawItems),
                allowNegotiation: true,
            );
        } catch (OrderException $exception) {
            return OrderProposalValidationResult::invalid([$exception->getMessage()], $proposal);
        }

        $commercialErrors = $this->detectCommercialTampering($proposal, $resolved, $business);

        if ($commercialErrors !== []) {
            return OrderProposalValidationResult::invalid($commercialErrors, $proposal);
        }

        $customerId = $proposal['customer_id'] ?? null;
        $customer = null;
        $conversationId = null;

        try {
            if ($customerId !== null && $customerId !== '') {
                $customer = $this->resolveOptionalCustomer($business, $customerId);
            }

            $conversationId = $this->resolveOptionalConversationId(
                $business,
                $proposal['conversation_id'] ?? null,
            );
        } catch (OrderException $exception) {
            return OrderProposalValidationResult::invalid([$exception->getMessage()], $proposal);
        }

        $customerName = $customer !== null
            ? $customer->name
            : $this->nullableString($proposal['customer_name'] ?? null);
        $customerPhone = $customer !== null
            ? $customer->phone
            : $this->nullableString($proposal['customer_phone'] ?? null);

        $currency = $business->currency ?: 'LKR';

        $sanitized = [
            'items' => array_map(static fn (array $item): array => [
                'product_variant_id' => $item['product_variant_id'],
                'quantity' => $item['quantity'],
            ], $resolved['items']),
            'customer_id' => $customer?->id,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'customer_phone_secondary' => $this->nullableString($proposal['customer_phone_secondary'] ?? null),
            'delivery_address' => $this->nullableString($proposal['delivery_address'] ?? null),
            'postal_code' => $this->nullableString($proposal['postal_code'] ?? null),
            'payment_method' => $this->nullableString($proposal['payment_method'] ?? null),
            'idempotency_key' => $this->nullableString($proposal['idempotency_key'] ?? null),
            'conversation_id' => $conversationId,
        ];

        return OrderProposalValidationResult::valid(
            items: $resolved['items'],
            subtotal: $resolved['subtotal'],
            total: $resolved['total'],
            currency: $currency,
            sanitizedInput: $sanitized,
            rawProposal: $proposal,
        );
    }

    /**
     * A line is a negotiation candidate only when the proposal says so explicitly:
     * `negotiated_unit_price`, or `unit_price` together with a truthy `is_negotiated`.
     * A bare differing `unit_price` is never silently accepted (tampering check).
     *
     * @param  list<mixed>  $rawItems
     * @return list<mixed>
     */
    private function withNegotiationCandidates(array $rawItems): array
    {
        $prepared = [];

        foreach ($rawItems as $raw) {
            if (! is_array($raw)) {
                $prepared[] = $raw;

                continue;
            }

            if (! $this->hasCommercialValue($raw['negotiated_unit_price'] ?? null)
                && $this->isTruthy($raw['is_negotiated'] ?? false)
                && $this->hasCommercialValue($raw['unit_price'] ?? null)) {
                $raw['negotiated_unit_price'] = $raw['unit_price'];
            }

            $prepared[] = $raw;
        }

        return $prepared;
    }

    private function isTruthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array{items: list<array<string, mixed>>, subtotal: string, total: string}  $resolved
     * @return list<string>
     */
    private function detectCommercialTampering(array $proposal, array $resolved, Business $business): array
    {
        $errors = [];
        $currency = $business->currency ?: 'LKR';

        if ($this->hasCommercialValue($proposal['currency'] ?? null)
            && (string) $proposal['currency'] !== $currency) {
            $errors[] = 'Proposed currency does not match the business currency.';
        }

        if ($this->hasCommercialValue($proposal['subtotal'] ?? null)) {
            try {
                $proposed = Money::of($proposal['subtotal'], 'Proposed subtotal');
                if ($proposed !== $resolved['subtotal']) {
                    $errors[] = 'Proposed subtotal does not match catalog pricing.';
                }
            } catch (\InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($this->hasCommercialValue($proposal['total'] ?? null)) {
            try {
                $proposed = Money::of($proposal['total'], 'Proposed total');
                if ($proposed !== $resolved['total']) {
                    $errors[] = 'Proposed total does not match catalog pricing.';
                }
            } catch (\InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        $rawItems = $proposal['items'] ?? [];

        if (! is_array($rawItems)) {
            return $errors;
        }

        foreach ($rawItems as $index => $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $resolvedItem = $resolved['items'][$index] ?? null;

            if ($resolvedItem === null) {
                continue;
            }

            if ($this->hasCommercialValue($raw['unit_price'] ?? null)) {
                try {
                    $proposed = Money::of($raw['unit_price'], 'Proposed unit price');
                    if ($proposed !== $resolvedItem['unit_price']) {
                        $errors[] = 'Proposed unit price does not match catalog selling price.';
                    }
                } catch (\InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                }
            }

            if ($this->hasCommercialValue($raw['line_total'] ?? null)) {
                try {
                    $proposed = Money::of($raw['line_total'], 'Proposed line total');
                    if ($proposed !== $resolvedItem['line_total']) {
                        $errors[] = 'Proposed line total does not match catalog pricing.';
                    }
                } catch (\InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                }
            }

            // Names/SKUs from AI are never authoritative; mismatch is not silently
            // substituted — catalog snapshots are used on persistence.
            if ($this->hasCommercialValue($raw['product_name'] ?? null)
                && (string) $raw['product_name'] !== $resolvedItem['product_name']) {
                $errors[] = 'Proposed product name does not match the catalog product.';
            }

            if ($this->hasCommercialValue($raw['sku'] ?? null)
                && (string) $raw['sku'] !== $resolvedItem['sku']) {
                $errors[] = 'Proposed SKU does not match the catalog variant.';
            }
        }

        return array_values(array_unique($errors));
    }

    private function hasCommercialValue(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    private function resolveOptionalCustomer(Business $business, mixed $customerId): Customer
    {
        if (! is_int($customerId) && ! (is_string($customerId) && ctype_digit((string) $customerId))) {
            throw new OrderException('Customer is invalid.');
        }

        $customer = Customer::query()->whereKey((int) $customerId)->first();

        if ($customer === null) {
            throw new OrderException('Customer not found.');
        }

        if ((int) $customer->business_id !== (int) $business->id) {
            throw new OrderException('Customer does not belong to this business.');
        }

        if (! $customer->is_active) {
            throw new OrderException('Inactive customers cannot be used on a new order.');
        }

        return $customer;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function resolveOptionalConversationId(Business $business, mixed $conversationId): ?int
    {
        if ($conversationId === null || $conversationId === '') {
            return null;
        }

        if (! is_int($conversationId) && ! (is_string($conversationId) && ctype_digit((string) $conversationId))) {
            throw new OrderException('Conversation is invalid.');
        }

        $conversation = Conversation::query()->whereKey((int) $conversationId)->first();

        if ($conversation === null) {
            throw new OrderException('Conversation not found.');
        }

        if ((int) $conversation->business_id !== (int) $business->id) {
            throw new OrderException('Conversation does not belong to this business.');
        }

        return (int) $conversation->id;
    }
}
