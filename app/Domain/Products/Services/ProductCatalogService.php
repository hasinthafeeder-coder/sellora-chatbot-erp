<?php

namespace App\Domain\Products\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Business-scoped catalog product operations for the workspace.
 *
 * Does not mutate inventory. stock_quantity on variants is preserved as a
 * legacy compatibility field and is never written by catalog forms.
 *
 * Fingerprint-affecting writes lock the parent businesses row first (same order as
 * BusinessKnowledgeGateService) so catalog INSERTs serialize with chatbot activation.
 * Authorization remains at the HTTP/policy boundary; callers pass the tenant Business.
 */
class ProductCatalogService
{
    public function __construct(
        private readonly CategoryService $categories,
        private readonly BusinessService $businesses,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Product>
     */
    public function paginateForBusiness(Business $business, ?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        return Product::query()
            ->where('business_id', $business->id)
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('name', 'like', $term)
                        ->orWhere('sku', 'like', $term);
                });
            })
            ->with(['category', 'variants'])
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{
     *     name: string,
     *     sku: string,
     *     description?: ?string,
     *     category_id?: ?int,
     *     is_active?: bool,
     *     variant_name?: ?string,
     *     variant_sku?: ?string,
     *     selling_price?: ?string|float|int,
     *     cost_price?: ?string|float|int|null,
     * }  $attributes
     */
    public function create(Business $business, array $attributes): Product
    {
        $name = $this->normalizeName($attributes['name'] ?? null);
        $sku = $this->normalizeSku($attributes['sku'] ?? null);
        $categoryId = $this->resolveCategoryId($business, $attributes['category_id'] ?? null);

        return DB::transaction(function () use ($business, $attributes, $name, $sku, $categoryId): Product {
            $lockedBusiness = $this->businesses->lockForUpdate($business);
            $this->assertUniqueProductSku($lockedBusiness, $sku);

            $product = Product::query()->create([
                'business_id' => $lockedBusiness->id,
                'category_id' => $categoryId,
                'sku' => $sku,
                'name' => $name,
                'description' => $this->normalizeDescription($attributes['description'] ?? null),
                'is_active' => (bool) ($attributes['is_active'] ?? true),
            ]);

            $this->createOptionalInitialVariant($product, $attributes);

            return $product->load(['category', 'variants']);
        });
    }

    /**
     * @param  array{
     *     name?: string,
     *     sku?: string,
     *     description?: ?string,
     *     category_id?: ?int|null,
     *     is_active?: bool,
     *     variants?: list<array{
     *         id: int,
     *         name?: string,
     *         sku?: string,
     *         price?: string|float|int,
     *         cost_price?: string|float|int|null,
     *         minimum_selling_price?: string|float|int|null,
     *         is_available?: bool,
     *     }>,
     * }  $attributes
     */
    public function update(Product $product, array $attributes): Product
    {
        $business = $product->business;

        if ($business === null) {
            throw new InvalidArgumentException('Product must belong to a business.');
        }

        return DB::transaction(function () use ($product, $business, $attributes): Product {
            $lockedBusiness = $this->businesses->lockForUpdate($business);

            if (array_key_exists('name', $attributes)) {
                $product->name = $this->normalizeName($attributes['name']);
            }

            if (array_key_exists('sku', $attributes)) {
                $sku = $this->normalizeSku($attributes['sku']);
                $this->assertUniqueProductSku($lockedBusiness, $sku, $product->id);
                $product->sku = $sku;
            }

            if (array_key_exists('description', $attributes)) {
                $product->description = $this->normalizeDescription($attributes['description']);
            }

            if (array_key_exists('category_id', $attributes)) {
                $product->category_id = $this->resolveCategoryId($lockedBusiness, $attributes['category_id']);
            }

            if (array_key_exists('is_active', $attributes)) {
                $product->is_active = (bool) $attributes['is_active'];
            }

            $product->save();

            if (array_key_exists('variants', $attributes) && is_array($attributes['variants'])) {
                $this->updateOwnedVariants($product, $attributes['variants']);
            }

            return $product->refresh()->load(['category', 'variants']);
        });
    }

    /**
     * Soft-deactivate a product. Prefer this over hard deletion when historically referenced.
     */
    public function deactivate(Product $product): Product
    {
        $business = $product->business;

        if ($business === null) {
            throw new InvalidArgumentException('Product must belong to a business.');
        }

        return DB::transaction(function () use ($product, $business): Product {
            $this->businesses->lockForUpdate($business);

            $product->is_active = false;
            $product->save();

            return $product->refresh();
        });
    }

    public function belongsToBusiness(Product $product, Business $business): bool
    {
        return (int) $product->business_id === (int) $business->id;
    }

    /**
     * @param  array{
     *     variant_name?: ?string,
     *     variant_sku?: ?string,
     *     selling_price?: ?string|float|int,
     *     cost_price?: ?string|float|int|null,
     * }  $attributes
     */
    private function createOptionalInitialVariant(Product $product, array $attributes): void
    {
        $sellingPrice = $attributes['selling_price'] ?? null;

        if ($sellingPrice === null || $sellingPrice === '') {
            return;
        }

        $variantName = trim((string) ($attributes['variant_name'] ?? $product->name));
        $variantSku = $this->normalizeSku($attributes['variant_sku'] ?? ($product->sku.'-V1'));

        if ($variantName === '') {
            throw new InvalidArgumentException('Variant name is required when setting a selling price.');
        }

        if (ProductVariant::query()->where('sku', $variantSku)->exists()) {
            throw new InvalidArgumentException('A variant with this SKU already exists.');
        }

        $price = $this->normalizeMoney($sellingPrice, 'Selling price');
        $minimum = $this->normalizeOptionalMoney($attributes['minimum_selling_price'] ?? null, 'Minimum selling price');
        $this->assertMinimumNotAbovePrice($minimum, $price);

        ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $variantSku,
            'name' => $variantName,
            'attributes' => null,
            'price' => $price,
            'minimum_selling_price' => $minimum,
            'cost_price' => $this->normalizeOptionalMoney($attributes['cost_price'] ?? null, 'Cost price'),
            'is_available' => true,
        ]);
    }

    /**
     * @param  list<array{
     *     id: int,
     *     name?: string,
     *     sku?: string,
     *     price?: string|float|int,
     *     cost_price?: string|float|int|null,
     *     is_available?: bool,
     * }>  $variants
     */
    private function updateOwnedVariants(Product $product, array $variants): void
    {
        foreach ($variants as $variantData) {
            $variantId = (int) ($variantData['id'] ?? 0);

            $variant = ProductVariant::query()
                ->whereKey($variantId)
                ->where('product_id', $product->id)
                ->first();

            if ($variant === null) {
                throw new InvalidArgumentException('Variant does not belong to this product.');
            }

            // Never accept stock_quantity from catalog forms.
            if (array_key_exists('stock_quantity', $variantData)) {
                throw new InvalidArgumentException('Catalog updates cannot modify stock quantity.');
            }

            if (array_key_exists('name', $variantData)) {
                $name = trim((string) $variantData['name']);
                if ($name === '') {
                    throw new InvalidArgumentException('Variant name is required.');
                }
                $variant->name = $name;
            }

            if (array_key_exists('sku', $variantData)) {
                $sku = $this->normalizeSku($variantData['sku']);
                $exists = ProductVariant::query()
                    ->where('sku', $sku)
                    ->whereKeyNot($variant->id)
                    ->exists();
                if ($exists) {
                    throw new InvalidArgumentException('A variant with this SKU already exists.');
                }
                $variant->sku = $sku;
            }

            if (array_key_exists('price', $variantData)) {
                $variant->price = $this->normalizeMoney($variantData['price'], 'Selling price');
            }

            if (array_key_exists('cost_price', $variantData)) {
                $variant->cost_price = $this->normalizeOptionalMoney($variantData['cost_price'], 'Cost price');
            }

            if (array_key_exists('minimum_selling_price', $variantData)) {
                $variant->minimum_selling_price = $this->normalizeOptionalMoney(
                    $variantData['minimum_selling_price'],
                    'Minimum selling price'
                );
            }

            // Re-check even when only the selling price changed (min must stay <= price).
            $this->assertMinimumNotAbovePrice($variant->minimum_selling_price, $variant->price);

            if (array_key_exists('is_available', $variantData)) {
                $variant->is_available = (bool) $variantData['is_available'];
            }

            $variant->save();
        }
    }

    /**
     * Domain rule (REQ-NEG): when both are set, minimum_selling_price <= price.
     */
    private function assertMinimumNotAbovePrice(mixed $minimum, mixed $price): void
    {
        if ($minimum === null || $minimum === '' || $price === null || $price === '') {
            return;
        }

        if (Money::compare(Money::of($minimum, 'Minimum selling price'), Money::of($price, 'Selling price')) > 0) {
            throw new InvalidArgumentException('Minimum selling price cannot be higher than the selling price.');
        }
    }

    private function resolveCategoryId(Business $business, mixed $categoryId): ?int
    {
        if ($categoryId === null || $categoryId === '') {
            return null;
        }

        $category = Category::query()->whereKey((int) $categoryId)->first();

        if ($category === null || ! $this->categories->belongsToBusiness($category, $business)) {
            throw new InvalidArgumentException('Category must belong to the active business.');
        }

        return (int) $category->id;
    }

    private function assertUniqueProductSku(Business $business, string $sku, ?int $ignoreId = null): void
    {
        $exists = Product::query()
            ->where('business_id', $business->id)
            ->where('sku', $sku)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw new InvalidArgumentException('A product with this SKU already exists for this business.');
        }
    }

    private function normalizeName(mixed $name): string
    {
        $normalized = trim((string) $name);

        if ($normalized === '') {
            throw new InvalidArgumentException('Product name is required.');
        }

        return $normalized;
    }

    private function normalizeSku(mixed $sku): string
    {
        $normalized = trim((string) $sku);

        if ($normalized === '') {
            throw new InvalidArgumentException('SKU is required.');
        }

        return $normalized;
    }

    private function normalizeDescription(mixed $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $normalized = trim((string) $description);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeMoney(mixed $value, string $label): string
    {
        return Money::of($value, $label);
    }

    private function normalizeOptionalMoney(mixed $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->normalizeMoney($value, $label);
    }
}
