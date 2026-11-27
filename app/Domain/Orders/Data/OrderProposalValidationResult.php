<?php

namespace App\Domain\Orders\Data;

/**
 * Outcome of validating an untrusted order proposal against catalog data.
 *
 * A valid result is never a confirmed sale — only a candidate for a `proposed` draft.
 */
final class OrderProposalValidationResult
{
    /**
     * @param  list<string>  $errors
     * @param  list<array{
     *     product_id: int,
     *     product_variant_id: int,
     *     product_name: string,
     *     variant_name: ?string,
     *     sku: string,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string
     * }>  $items
     * @param  array<string, mixed>|null  $sanitizedInput  Fields safe to persist after validation
     */
    public function __construct(
        private readonly bool $valid,
        private readonly array $errors = [],
        private readonly array $items = [],
        private readonly ?string $subtotal = null,
        private readonly ?string $total = null,
        private readonly ?string $currency = null,
        private readonly ?array $sanitizedInput = null,
        private readonly ?array $rawProposal = null,
    ) {}

    public static function invalid(array $errors, ?array $rawProposal = null): self
    {
        return new self(
            valid: false,
            errors: array_values($errors),
            rawProposal: $rawProposal,
        );
    }

    /**
     * @param  list<array{
     *     product_id: int,
     *     product_variant_id: int,
     *     product_name: string,
     *     variant_name: ?string,
     *     sku: string,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string
     * }>  $items
     * @param  array<string, mixed>  $sanitizedInput
     * @param  array<string, mixed>  $rawProposal
     */
    public static function valid(
        array $items,
        string $subtotal,
        string $total,
        string $currency,
        array $sanitizedInput,
        array $rawProposal,
    ): self {
        return new self(
            valid: true,
            errors: [],
            items: $items,
            subtotal: $subtotal,
            total: $total,
            currency: $currency,
            sanitizedInput: $sanitizedInput,
            rawProposal: $rawProposal,
        );
    }

    public function isValid(): bool
    {
        return $this->valid;
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return list<array{
     *     product_id: int,
     *     product_variant_id: int,
     *     product_name: string,
     *     variant_name: ?string,
     *     sku: string,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string
     * }>
     */
    public function items(): array
    {
        return $this->items;
    }

    public function subtotal(): ?string
    {
        return $this->subtotal;
    }

    public function total(): ?string
    {
        return $this->total;
    }

    public function currency(): ?string
    {
        return $this->currency;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function sanitizedInput(): ?array
    {
        return $this->sanitizedInput;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function rawProposal(): ?array
    {
        return $this->rawProposal;
    }
}
