<?php

namespace App\Domain\Orders\Support;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Products\Models\ProductVariant;

/**
 * Resolves sellable order lines from authoritative catalog data.
 *
 * Client/AI prices, names, and ownership identifiers are never trusted.
 * Shared by draft creation and proposal validation.
 */
class OrderLineResolver
{
    public function __construct(
        private readonly NegotiatedPriceGuard $negotiation = new NegotiatedPriceGuard,
    ) {}

    /**
     * @param  list<array{product_variant_id?: mixed, quantity?: mixed, negotiated_unit_price?: mixed}>  $rawItems
     * @return array{
     *     items: list<array{
     *         is_negotiated: bool,
     *         list_unit_price: ?string,
     *         product_id: int,
     *         product_variant_id: int,
     *         product_name: string,
     *         variant_name: ?string,
     *         sku: string,
     *         quantity: int,
     *         unit_price: string,
     *         line_total: string
     *     }>,
     *     subtotal: string,
     *     total: string
     * }
     */
    public function resolve(Business $business, array $rawItems, bool $allowNegotiation = false): array
    {
        if ($rawItems === []) {
            throw new OrderException('At least one order item is required.');
        }

        $lines = [];
        $subtotal = Money::zero();
        $seenVariantIds = [];

        foreach ($rawItems as $raw) {
            $variantId = $raw['product_variant_id'] ?? null;
            $quantity = $raw['quantity'] ?? null;

            if (! is_int($variantId) && ! (is_string($variantId) && ctype_digit((string) $variantId))) {
                throw new OrderException('Each item requires a valid product variant.');
            }

            $variantId = (int) $variantId;

            if (isset($seenVariantIds[$variantId])) {
                throw new OrderException('Duplicate variants are not allowed on the same draft order.');
            }

            $seenVariantIds[$variantId] = true;

            if (! is_int($quantity) && ! (is_string($quantity) && ctype_digit((string) $quantity))) {
                throw new OrderException('Each item requires a positive integer quantity.');
            }

            $quantity = (int) $quantity;

            if ($quantity < 1) {
                throw new OrderException('Each item requires a positive integer quantity.');
            }

            $variant = ProductVariant::query()
                ->with('product')
                ->whereKey($variantId)
                ->first();

            if ($variant === null || $variant->product === null) {
                throw new OrderException('Product variant not found.');
            }

            if ((int) $variant->product->business_id !== (int) $business->id) {
                throw new OrderException('Variant does not belong to this business.');
            }

            if (! $variant->product->is_active) {
                throw new OrderException('Inactive products cannot be added to a new order.');
            }

            if (! $variant->is_available) {
                throw new OrderException('Unavailable variants cannot be added to a new order.');
            }

            // Negotiated prices are honoured only when the caller explicitly opts in
            // (proposal validation). Staff drafts and other paths always use catalog price.
            $pricing = $this->negotiation->resolve(
                $variant,
                $allowNegotiation ? ($raw['negotiated_unit_price'] ?? null) : null,
            );

            $unitPrice = $pricing['unit_price'];
            $lineTotal = Money::multiply($unitPrice, $quantity);
            $subtotal = Money::add($subtotal, $lineTotal);

            $lines[] = [
                'is_negotiated' => $pricing['is_negotiated'],
                'list_unit_price' => $pricing['list_unit_price'],
                'product_id' => (int) $variant->product_id,
                'product_variant_id' => (int) $variant->id,
                'product_name' => $variant->product->name,
                'variant_name' => $variant->name,
                'sku' => $variant->sku !== '' ? $variant->sku : $variant->product->sku,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        // No discounts/taxes — unlocked under §32. Subtotal equals total.
        return [
            'items' => $lines,
            'subtotal' => $subtotal,
            'total' => $subtotal,
        ];
    }
}
