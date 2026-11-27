<?php

namespace App\Domain\Inventory\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Exceptions\InventoryException;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Support\ProductVariantStockMutator;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sole authority for stock quantity changes.
 *
 * Controllers and AI must not mutate stock_quantity directly.
 * Concurrent updates rely on row locks inside a database transaction.
 */
class StockMovementService
{
    public const LEGACY_OPENING_REFERENCE = 'migration:legacy-opening-balance';

    /**
     * @param  array{
     *     quantity: int,
     *     reason?: ?string,
     *     reference?: ?string,
     *     idempotency_key?: ?string,
     *     user?: ?User,
     * }  $options
     */
    public function openingBalance(Business $business, ProductVariant $variant, array $options): StockMovement
    {
        $quantity = $this->requirePositiveQuantity($options['quantity'] ?? null, 'Opening balance');

        return $this->apply(
            business: $business,
            variant: $variant,
            type: StockMovementType::OpeningBalance,
            quantityDelta: $quantity,
            reason: $this->nullableString($options['reason'] ?? null),
            reference: $this->nullableString($options['reference'] ?? null),
            idempotencyKey: $this->nullableString($options['idempotency_key'] ?? null),
            user: $options['user'] ?? null,
            requireReason: false,
        );
    }

    /**
     * @param  array{
     *     quantity: int,
     *     reason?: ?string,
     *     reference?: ?string,
     *     idempotency_key?: ?string,
     *     user?: ?User,
     * }  $options
     */
    public function receive(Business $business, ProductVariant $variant, array $options): StockMovement
    {
        $quantity = $this->requirePositiveQuantity($options['quantity'] ?? null, 'Receipt');

        return $this->apply(
            business: $business,
            variant: $variant,
            type: StockMovementType::Receipt,
            quantityDelta: $quantity,
            reason: $this->nullableString($options['reason'] ?? null),
            reference: $this->nullableString($options['reference'] ?? null),
            idempotencyKey: $this->nullableString($options['idempotency_key'] ?? null),
            user: $options['user'] ?? null,
            requireReason: false,
        );
    }

    /**
     * @param  array{
     *     quantity: int,
     *     reason?: ?string,
     *     reference?: ?string,
     *     idempotency_key?: ?string,
     *     user?: ?User,
     * }  $options
     */
    public function issue(Business $business, ProductVariant $variant, array $options): StockMovement
    {
        $quantity = $this->requirePositiveQuantity($options['quantity'] ?? null, 'Issue');

        return $this->apply(
            business: $business,
            variant: $variant,
            type: StockMovementType::Issue,
            quantityDelta: -$quantity,
            reason: $this->nullableString($options['reason'] ?? null),
            reference: $this->nullableString($options['reference'] ?? null),
            idempotencyKey: $this->nullableString($options['idempotency_key'] ?? null),
            user: $options['user'] ?? null,
            requireReason: false,
        );
    }

    /**
     * @param  array{
     *     quantity_delta: int,
     *     reason: string,
     *     reference?: ?string,
     *     idempotency_key?: ?string,
     *     user?: ?User,
     * }  $options
     */
    public function adjust(Business $business, ProductVariant $variant, array $options): StockMovement
    {
        $delta = $options['quantity_delta'] ?? null;

        if (! is_int($delta) && ! (is_string($delta) && is_numeric($delta))) {
            throw new InventoryException('Adjustment quantity delta must be a non-zero integer.');
        }

        $delta = (int) $delta;

        if ($delta === 0) {
            throw new InventoryException('Adjustment quantity delta must be a non-zero integer.');
        }

        return $this->apply(
            business: $business,
            variant: $variant,
            type: StockMovementType::Adjustment,
            quantityDelta: $delta,
            reason: $this->nullableString($options['reason'] ?? null),
            reference: $this->nullableString($options['reference'] ?? null),
            idempotencyKey: $this->nullableString($options['idempotency_key'] ?? null),
            user: $options['user'] ?? null,
            requireReason: true,
        );
    }

    /**
     * Record an opening-balance movement for an existing legacy stock quantity
     * without changing product_variants.stock_quantity.
     */
    public function recordLegacyOpeningBalance(Business $business, ProductVariant $variant): ?StockMovement
    {
        return DB::transaction(function () use ($business, $variant): ?StockMovement {
            $locked = $this->lockOwnedVariant($business, $variant);

            $existing = StockMovement::query()
                ->where('business_id', $business->id)
                ->where('product_variant_id', $locked->id)
                ->where('reference', self::LEGACY_OPENING_REFERENCE)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $quantity = (int) $locked->stock_quantity;

            if ($quantity <= 0) {
                return null;
            }

            return StockMovement::query()->create([
                'business_id' => $business->id,
                'product_variant_id' => $locked->id,
                'movement_type' => StockMovementType::OpeningBalance,
                'quantity_delta' => $quantity,
                'resulting_quantity' => $quantity,
                'reason' => 'Legacy stock preserved as opening balance',
                'reference' => self::LEGACY_OPENING_REFERENCE,
                'created_by_user_id' => null,
                'idempotency_key' => 'legacy-opening:'.$locked->id,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * @return LengthAwarePaginator<int, ProductVariant>
     */
    public function paginateStockForBusiness(Business $business, ?string $search = null, int $perPage = 20): LengthAwarePaginator
    {
        return ProductVariant::query()
            ->whereHas('product', fn ($query) => $query->where('business_id', $business->id))
            ->with(['product'])
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('name', 'like', $term)
                        ->orWhere('sku', 'like', $term)
                        ->orWhereHas('product', function ($productQuery) use ($term) {
                            $productQuery->where('name', 'like', $term)
                                ->orWhere('sku', 'like', $term);
                        });
                });
            })
            ->orderBy('sku')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return LengthAwarePaginator<int, StockMovement>
     */
    public function paginateMovementsForVariant(
        Business $business,
        ProductVariant $variant,
        int $perPage = 25,
    ): LengthAwarePaginator {
        $this->assertVariantBelongsToBusiness($business, $variant);

        return StockMovement::query()
            ->where('business_id', $business->id)
            ->where('product_variant_id', $variant->id)
            ->with(['createdByUser'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function assertVariantBelongsToBusiness(Business $business, ProductVariant $variant): void
    {
        $variant->loadMissing('product');

        if ($variant->product === null || (int) $variant->product->business_id !== (int) $business->id) {
            throw new InventoryException('Variant does not belong to this business.');
        }
    }

    private function apply(
        Business $business,
        ProductVariant $variant,
        StockMovementType $type,
        int $quantityDelta,
        ?string $reason,
        ?string $reference,
        ?string $idempotencyKey,
        ?User $user,
        bool $requireReason,
    ): StockMovement {
        if ($requireReason && ($reason === null || $reason === '')) {
            throw new InventoryException('A reason is required for stock adjustments.');
        }

        try {
            return DB::transaction(function () use (
                $business,
                $variant,
                $type,
                $quantityDelta,
                $reason,
                $reference,
                $idempotencyKey,
                $user,
            ): StockMovement {
                if ($idempotencyKey !== null) {
                    $existing = StockMovement::query()
                        ->where('business_id', $business->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing !== null) {
                        $this->assertIdempotentReplayMatches(
                            $existing,
                            $variant,
                            $type,
                            $quantityDelta,
                        );

                        return $existing;
                    }
                }

                $locked = $this->lockOwnedVariant($business, $variant);
                $current = (int) $locked->stock_quantity;
                $resulting = $current + $quantityDelta;

                if ($resulting < 0) {
                    throw new InventoryException('Stock quantity cannot become negative.');
                }

                $movement = StockMovement::query()->create([
                    'business_id' => $business->id,
                    'product_variant_id' => $locked->id,
                    'movement_type' => $type,
                    'quantity_delta' => $quantityDelta,
                    'resulting_quantity' => $resulting,
                    'reason' => $reason,
                    'reference' => $reference,
                    'created_by_user_id' => $user?->id,
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => now(),
                ]);

                ProductVariantStockMutator::run(function () use ($locked, $resulting): void {
                    $locked->stock_quantity = $resulting;
                    $locked->save();
                });

                return $movement;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Re-query outside the rolled-back transaction so Postgres aborted-tx
            // state cannot block the idempotent lookup after a concurrent insert.
            if ($idempotencyKey === null) {
                throw $exception;
            }

            $existing = StockMovement::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertIdempotentReplayMatches(
                $existing,
                $variant,
                $type,
                $quantityDelta,
            );

            return $existing;
        }
    }

    private function lockOwnedVariant(Business $business, ProductVariant $variant): ProductVariant
    {
        $locked = ProductVariant::query()
            ->whereKey($variant->id)
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            throw new InventoryException('Product variant not found.');
        }

        $locked->load('product');
        $this->assertVariantBelongsToBusiness($business, $locked);

        return $locked;
    }

    /**
     * Idempotent replay must reuse the same movement identity.
     * Variant, type, and signed quantity delta are compared as integers/enum values
     * (no floating-point quantity comparisons).
     */
    private function assertIdempotentReplayMatches(
        StockMovement $existing,
        ProductVariant $variant,
        StockMovementType $type,
        int $quantityDelta,
    ): void {
        $sameVariant = (int) $existing->product_variant_id === (int) $variant->id;
        $sameType = $existing->movement_type === $type;
        $sameQuantity = (int) $existing->quantity_delta === $quantityDelta;

        if ($sameVariant && $sameType && $sameQuantity) {
            return;
        }

        throw new InventoryException(
            'Idempotency key was already used for a different stock movement.'
        );
    }

    private function requirePositiveQuantity(mixed $quantity, string $label): int
    {
        if (! is_int($quantity) && ! (is_string($quantity) && ctype_digit((string) $quantity))) {
            throw new InventoryException("{$label} quantity must be a positive integer.");
        }

        $value = (int) $quantity;

        if ($value <= 0) {
            throw new InventoryException("{$label} quantity must be a positive integer.");
        }

        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }
}
