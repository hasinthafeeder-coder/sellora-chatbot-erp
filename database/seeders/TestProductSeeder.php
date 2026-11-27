<?php

namespace Database\Seeders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Database\Seeder;

/**
 * Seeds the AI Sales Proof v0.1 fictional catalog.
 *
 * THIS IS TEST DATA ONLY — not a real merchant catalog.
 * Products are always owned by a business for tenant isolation.
 * Stock is applied through the inventory domain (opening balances).
 */
class TestProductSeeder extends Seeder
{
    public const PRODUCT_SKU = 'TEST-WLD-001';

    public function run(?Business $business = null): void
    {
        $business ??= $this->resolveTestBusiness();
        $stockMovements = app(StockMovementService::class);

        $product = Product::query()->updateOrCreate(
            [
                'business_id' => $business->id,
                'sku' => self::PRODUCT_SKU,
            ],
            [
                'name' => "Women's Linen Dress",
                'description' => implode("\n", [
                    '[TEST DATA] Fictional product for Sellora AI Sales Proof v0.1.',
                    '',
                    "A lightweight women's linen dress suitable for casual and everyday wear.",
                    '',
                    'Features:',
                    '- Lightweight linen-style fabric',
                    '- Comfortable fit',
                    '- Suitable for everyday wear',
                    '',
                    'FAQ:',
                    '- COD is available.',
                    '- Customers can choose colour and size.',
                    '- Black XL is currently unavailable.',
                    '- Delivery fees and delivery times are NOT currently configured.',
                ]),
                'is_active' => true,
            ]
        );

        $variants = [
            ['colour' => 'Black', 'size' => 'S', 'stock' => 5],
            ['colour' => 'Black', 'size' => 'M', 'stock' => 10],
            ['colour' => 'Black', 'size' => 'L', 'stock' => 3],
            ['colour' => 'Black', 'size' => 'XL', 'stock' => 0],
            ['colour' => 'White', 'size' => 'S', 'stock' => 4],
            ['colour' => 'White', 'size' => 'M', 'stock' => 8],
            ['colour' => 'White', 'size' => 'L', 'stock' => 5],
            ['colour' => 'White', 'size' => 'XL', 'stock' => 2],
            ['colour' => 'Pink', 'size' => 'S', 'stock' => 2],
            ['colour' => 'Pink', 'size' => 'M', 'stock' => 4],
            ['colour' => 'Pink', 'size' => 'L', 'stock' => 0],
            ['colour' => 'Pink', 'size' => 'XL', 'stock' => 0],
        ];

        foreach ($variants as $variant) {
            $sku = sprintf(
                'TEST-WLD-%s-%s',
                strtoupper(substr($variant['colour'], 0, 3)),
                $variant['size']
            );

            $model = ProductVariant::query()->updateOrCreate(
                ['sku' => $sku],
                [
                    'product_id' => $product->id,
                    'name' => "{$variant['colour']} / {$variant['size']}",
                    'attributes' => [
                        'colour' => $variant['colour'],
                        'size' => $variant['size'],
                        'is_test_data' => true,
                    ],
                    'price' => 3490.00,
                    'is_available' => $variant['stock'] > 0,
                ]
            );

            if ($variant['stock'] <= 0) {
                continue;
            }

            if ((int) $model->stock_quantity === (int) $variant['stock']) {
                continue;
            }

            if ((int) $model->stock_quantity === 0) {
                $stockMovements->openingBalance($business, $model, [
                    'quantity' => $variant['stock'],
                    'reason' => 'Test catalog seed opening balance',
                    'reference' => 'seed:'.self::PRODUCT_SKU,
                    'idempotency_key' => 'seed-opening:'.$sku,
                ]);
            }
        }
    }

    private function resolveTestBusiness(): Business
    {
        $existing = Business::query()->where('slug', 'test-catalog-business')->first();

        if ($existing !== null) {
            return $existing;
        }

        return app(BusinessService::class)->create([
            'name' => 'Test Catalog Business',
            'slug' => 'test-catalog-business',
        ]);
    }
}
