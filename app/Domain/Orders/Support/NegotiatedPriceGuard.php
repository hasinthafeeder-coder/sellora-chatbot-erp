<?php

namespace App\Domain\Orders\Support;

use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Products\Models\ProductVariant;
use InvalidArgumentException;

/**
 * REQ-NEG — server-side enforcement of negotiated unit prices.
 *
 * Rules (Task 32 Decision 5, Q3):
 * - Floor = ProductVariant::effectiveMinimumSellingPrice() (null minimum => catalog price).
 * - A negotiated price below the floor is rejected. Prompts alone never enforce this.
 * - A negotiated price above the catalog selling price is rejected (negotiation only
 *   lowers a price to a value the owner pre-approved via the floor).
 * - A negotiated price equal to the catalog price is not a negotiation.
 * - Purchase cost is never consulted.
 */
class NegotiatedPriceGuard
{
    /**
     * @return array{unit_price: string, is_negotiated: bool, list_unit_price: ?string}
     *
     * @throws OrderException
     */
    public function resolve(ProductVariant $variant, mixed $candidate, ?string $listPriceSnapshot = null): array
    {
        // `$listPriceSnapshot` lets a renegotiation keep the line's create-time catalog
        // price as the ceiling instead of a catalog price that may have drifted.
        $listPrice = Money::of($listPriceSnapshot ?? $variant->price, 'Selling price');

        if ($candidate === null || $candidate === '') {
            return [
                'unit_price' => $listPrice,
                'is_negotiated' => false,
                'list_unit_price' => null,
            ];
        }

        try {
            $negotiated = Money::of($candidate, 'Negotiated unit price');
        } catch (InvalidArgumentException $exception) {
            throw new OrderException($exception->getMessage(), previous: $exception);
        }

        $label = $variant->sku !== '' ? $variant->sku : '#'.$variant->id;

        $floor = Money::of($variant->effectiveMinimumSellingPrice(), 'Minimum selling price');

        if (Money::compare($negotiated, $floor) < 0) {
            throw new OrderException(
                "Negotiated unit price for {$label} is below the minimum selling price."
            );
        }

        $comparison = Money::compare($negotiated, $listPrice);

        if ($comparison > 0) {
            throw new OrderException(
                "Negotiated unit price for {$label} cannot exceed the catalog selling price."
            );
        }

        if ($comparison === 0) {
            return [
                'unit_price' => $listPrice,
                'is_negotiated' => false,
                'list_unit_price' => null,
            ];
        }

        return [
            'unit_price' => $negotiated,
            'is_negotiated' => true,
            'list_unit_price' => $listPrice,
        ];
    }
}
