<?php

namespace App\Domain\Purchases\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Inventory\Exceptions\InventoryException;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Purchases\Enums\PurchaseStatus;
use App\Domain\Purchases\Exceptions\PurchaseException;
use App\Domain\Purchases\Models\Purchase;
use App\Domain\Purchases\Models\PurchaseItem;
use App\Domain\Suppliers\Models\Supplier;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Business-scoped purchases. Stock increases only on receive via inventory domain.
 *
 * Controllers must not write stock_quantity or invent payment/approval workflows.
 */
class PurchaseService
{
    public function __construct(
        private readonly StockMovementService $stockMovements,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Purchase>
     */
    public function paginateForBusiness(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        return Purchase::query()
            ->where('business_id', $business->id)
            ->with(['supplier'])
            ->withCount('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function assertBelongsToBusiness(Business $business, Purchase $purchase): void
    {
        if ((int) $purchase->business_id !== (int) $business->id) {
            throw new PurchaseException('Purchase does not belong to this business.');
        }
    }

    /**
     * Active suppliers for the create-purchase UI.
     *
     * @return Collection<int, Supplier>
     */
    public function activeSuppliersForBusiness(Business $business): Collection
    {
        return Supplier::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * Purchasable variants for the create-purchase UI.
     *
     * @return Collection<int, ProductVariant>
     */
    public function purchasableVariantsForBusiness(Business $business): Collection
    {
        return ProductVariant::query()
            ->where('is_available', true)
            ->whereHas('product', function ($query) use ($business) {
                $query->where('business_id', $business->id)
                    ->where('is_active', true);
            })
            ->with(['product'])
            ->orderBy('sku')
            ->get();
    }

    /**
     * Create a draft purchase. Does not mutate stock.
     *
     * @param  array{
     *     items: list<array{product_variant_id: int|string, quantity: int|string, unit_cost: mixed}>,
     *     supplier_id?: int|string|null,
     *     notes?: ?string,
     *     user?: ?User,
     * }  $input
     */
    public function createDraft(Business $business, array $input): Purchase
    {
        $supplierId = $this->resolveOptionalSupplierId($business, $input['supplier_id'] ?? null);
        $lines = $this->buildLines($business, $input['items'] ?? []);

        return DB::transaction(function () use ($business, $input, $supplierId, $lines): Purchase {
            $purchase = Purchase::query()->create([
                'business_id' => $business->id,
                'supplier_id' => $supplierId,
                'created_by_user_id' => $input['user']?->id ?? null,
                'status' => PurchaseStatus::Draft,
                'subtotal' => $lines['subtotal'],
                'total' => $lines['total'],
                'currency' => $business->currency ?: 'LKR',
                'notes' => $this->nullableString($input['notes'] ?? null),
                'received_at' => null,
            ]);

            foreach ($lines['items'] as $item) {
                PurchaseItem::query()->create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'],
                    'product_name' => $item['product_name'],
                    'variant_name' => $item['variant_name'],
                    'sku' => $item['sku'],
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'line_total' => $item['line_total'],
                ]);
            }

            return $purchase->load(['items', 'supplier']);
        });
    }

    /**
     * Receive a draft purchase: increase stock via StockMovementService, then mark received.
     *
     * Idempotent for already-received purchases. Concurrent callers serialize on the
     * purchase row lock; stock movements use per-line idempotency keys.
     */
    public function receive(Business $business, Purchase $purchase, ?User $user = null): Purchase
    {
        $this->assertBelongsToBusiness($business, $purchase);

        try {
            return DB::transaction(function () use ($business, $purchase, $user): Purchase {
                $locked = Purchase::query()
                    ->whereKey($purchase->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    throw new PurchaseException('Purchase not found.');
                }

                $this->assertBelongsToBusiness($business, $locked);

                if ($locked->isReceived()) {
                    return $locked->load(['items', 'supplier']);
                }

                if (! $locked->isDraft()) {
                    throw new PurchaseException('Only draft purchases can be received.');
                }

                $items = PurchaseItem::query()
                    ->where('purchase_id', $locked->id)
                    ->orderBy('id')
                    ->get();

                if ($items->isEmpty()) {
                    throw new PurchaseException('Purchase has no line items to receive.');
                }

                foreach ($items as $item) {
                    $variant = ProductVariant::query()
                        ->with('product')
                        ->whereKey($item->product_variant_id)
                        ->first();

                    if ($variant === null) {
                        throw new PurchaseException('Purchase line variant no longer exists.');
                    }

                    $this->stockMovements->receive($business, $variant, [
                        'quantity' => (int) $item->quantity,
                        'reason' => 'Purchase receipt #'.$locked->id,
                        'reference' => $item->stockMovementReference(),
                        'idempotency_key' => $item->stockMovementIdempotencyKey(),
                        'user' => $user,
                    ]);
                }

                $locked->status = PurchaseStatus::Received;
                $locked->received_at = now();
                $locked->save();

                return $locked->load(['items', 'supplier']);
            });
        } catch (InventoryException $exception) {
            throw new PurchaseException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param  list<array{product_variant_id?: mixed, quantity?: mixed, unit_cost?: mixed}>  $rawItems
     * @return array{
     *     items: list<array{
     *         product_id: int,
     *         product_variant_id: int,
     *         product_name: string,
     *         variant_name: ?string,
     *         sku: string,
     *         quantity: int,
     *         unit_cost: string,
     *         line_total: string
     *     }>,
     *     subtotal: string,
     *     total: string
     * }
     */
    private function buildLines(Business $business, array $rawItems): array
    {
        if ($rawItems === []) {
            throw new PurchaseException('At least one purchase item is required.');
        }

        $lines = [];
        $subtotal = Money::zero();
        $seenVariantIds = [];

        foreach ($rawItems as $raw) {
            $variantId = $raw['product_variant_id'] ?? null;
            $quantity = $raw['quantity'] ?? null;

            if (! is_int($variantId) && ! (is_string($variantId) && ctype_digit((string) $variantId))) {
                throw new PurchaseException('Each item requires a valid product variant.');
            }

            $variantId = (int) $variantId;

            if (isset($seenVariantIds[$variantId])) {
                throw new PurchaseException('Duplicate variants are not allowed on the same purchase.');
            }

            $seenVariantIds[$variantId] = true;

            if (! is_int($quantity) && ! (is_string($quantity) && ctype_digit((string) $quantity))) {
                throw new PurchaseException('Each item requires a positive integer quantity.');
            }

            $quantity = (int) $quantity;

            if ($quantity < 1) {
                throw new PurchaseException('Each item requires a positive integer quantity.');
            }

            try {
                $unitCost = Money::of($raw['unit_cost'] ?? null, 'Purchase cost');
            } catch (\InvalidArgumentException $exception) {
                throw new PurchaseException($exception->getMessage(), 0, $exception);
            }

            $variant = ProductVariant::query()
                ->with('product')
                ->whereKey($variantId)
                ->first();

            if ($variant === null || $variant->product === null) {
                throw new PurchaseException('Product variant not found.');
            }

            if ((int) $variant->product->business_id !== (int) $business->id) {
                throw new PurchaseException('Variant does not belong to this business.');
            }

            if (! $variant->product->is_active) {
                throw new PurchaseException('Inactive products cannot be added to a new purchase.');
            }

            if (! $variant->is_available) {
                throw new PurchaseException('Unavailable variants cannot be added to a new purchase.');
            }

            $lineTotal = Money::multiply($unitCost, $quantity);
            $subtotal = Money::add($subtotal, $lineTotal);

            $lines[] = [
                'product_id' => (int) $variant->product_id,
                'product_variant_id' => (int) $variant->id,
                'product_name' => $variant->product->name,
                'variant_name' => $variant->name,
                'sku' => $variant->sku !== '' ? $variant->sku : $variant->product->sku,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
            ];
        }

        return [
            'items' => $lines,
            'subtotal' => $subtotal,
            'total' => $subtotal,
        ];
    }

    private function resolveOptionalSupplierId(Business $business, mixed $supplierId): ?int
    {
        if ($supplierId === null || $supplierId === '') {
            return null;
        }

        if (! is_int($supplierId) && ! (is_string($supplierId) && ctype_digit((string) $supplierId))) {
            throw new PurchaseException('Supplier is invalid.');
        }

        $supplier = Supplier::query()->whereKey((int) $supplierId)->first();

        if ($supplier === null) {
            throw new PurchaseException('Supplier not found.');
        }

        if ((int) $supplier->business_id !== (int) $business->id) {
            throw new PurchaseException('Supplier does not belong to this business.');
        }

        if (! $supplier->is_active) {
            throw new PurchaseException('Inactive suppliers cannot be used on a new purchase.');
        }

        return (int) $supplier->id;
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
