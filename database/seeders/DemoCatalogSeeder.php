<?php

namespace Database\Seeders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\CategoryService;
use App\Domain\Products\Services\ProductCatalogService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Seeds a fictional 25-product demo catalog for one explicit business.
 *
 * TEST / DEMO DATA ONLY — not a real merchant catalog.
 * Stock is initialized only through StockMovementService::openingBalance.
 * Re-runs are idempotent by stable DEMO-* SKUs and never reset existing stock.
 */
class DemoCatalogSeeder extends Seeder
{
    public const SKU_PREFIX = 'DEMO-';

    public const TEST_BUSINESS_SLUG = 'test-catalog-business';

    public const DEMO_MARKER = 'is_demo_data';

    /**
     * @return array{
     *     business_id: int,
     *     business_slug: string,
     *     created: int,
     *     already_present: int,
     *     stock_initialized: int,
     *     stock_skipped: int,
     *     final_demo_product_count: int
     * }
     */
    public function run(?Business $business = null): array
    {
        if ($business === null) {
            throw new InvalidArgumentException(
                'DemoCatalogSeeder requires an explicit Business. Use sellora:seed-demo-catalog --business=...'
            );
        }

        $catalog = app(ProductCatalogService::class);
        $categories = app(CategoryService::class);
        $stockMovements = app(StockMovementService::class);

        $created = 0;
        $alreadyPresent = 0;
        $stockInitialized = 0;
        $stockSkipped = 0;

        $categoryIds = $this->ensureCategories($business, $categories);

        return DB::transaction(function () use (
            $business,
            $catalog,
            $stockMovements,
            $categoryIds,
            &$created,
            &$alreadyPresent,
            &$stockInitialized,
            &$stockSkipped,
        ): array {
            foreach ($this->definitions() as $definition) {
                $definition['variant_sku'] = $this->variantSkuForBusiness($business, $definition['sku']);

                $existing = Product::query()
                    ->where('business_id', $business->id)
                    ->where('sku', $definition['sku'])
                    ->with('variants')
                    ->first();

                if ($existing !== null) {
                    $alreadyPresent++;
                    $variant = $this->resolveDemoVariant($existing, $definition);

                    if ($this->shouldInitializeStock($business, $variant, $definition)) {
                        $this->initializeStock($stockMovements, $business, $variant, $definition);
                        $stockInitialized++;
                    } else {
                        $stockSkipped++;
                    }

                    continue;
                }

                $product = $catalog->create($business, [
                    'name' => $definition['name'],
                    'sku' => $definition['sku'],
                    'description' => $definition['description'],
                    'category_id' => $categoryIds[$definition['category']],
                    'is_active' => true,
                    'variant_name' => $definition['name'],
                    'variant_sku' => $definition['variant_sku'],
                    'selling_price' => $definition['price'],
                ]);

                $variant = $product->variants()->first();

                if ($variant === null) {
                    throw new RuntimeException(
                        'Demo catalog create failed to produce a variant for '.$definition['sku']
                    );
                }

                $variant->attributes = [
                    self::DEMO_MARKER => true,
                    'brand' => $definition['brand'],
                    'demo_key' => $definition['demo_key'],
                ];
                $variant->is_available = $definition['stock'] > 0;
                $variant->save();

                $created++;
                $variant = $variant->fresh();

                if ($this->shouldInitializeStock($business, $variant, $definition)) {
                    $this->initializeStock($stockMovements, $business, $variant, $definition);
                    $stockInitialized++;
                } else {
                    $stockSkipped++;
                }
            }

            $finalCount = Product::query()
                ->where('business_id', $business->id)
                ->where('sku', 'like', self::SKU_PREFIX.'%')
                ->count();

            return [
                'business_id' => (int) $business->id,
                'business_slug' => (string) $business->slug,
                'created' => $created,
                'already_present' => $alreadyPresent,
                'stock_initialized' => $stockInitialized,
                'stock_skipped' => $stockSkipped,
                'final_demo_product_count' => $finalCount,
            ];
        });
    }

    /**
     * Stable demo SKUs owned by this seeder for a business.
     *
     * @return list<string>
     */
    public static function demoSkus(): array
    {
        return array_column(self::staticDefinitions(), 'sku');
    }

    /**
     * @param  array{variant_sku: string, stock: int, brand: string, demo_key: string}  $definition
     */
    private function resolveDemoVariant(Product $product, array $definition): ProductVariant
    {
        $variant = $product->variants->first(
            fn (ProductVariant $candidate): bool => $candidate->sku === $definition['variant_sku']
        ) ?? $product->variants->first();

        if ($variant === null) {
            throw new RuntimeException(
                'Existing demo product '.$definition['sku'].' has no variant to initialize.'
            );
        }

        return $variant;
    }

    /**
     * @param  array{sku: string, stock: int}  $definition
     */
    private function shouldInitializeStock(
        Business $business,
        ProductVariant $variant,
        array $definition,
    ): bool {
        if ($definition['stock'] <= 0) {
            return false;
        }

        // Never top up after real movements have changed on-hand quantity.
        if ((int) $variant->stock_quantity !== 0) {
            return false;
        }

        // If this seeder already recorded an opening balance, do not re-apply
        // even when quantity later returned to zero (idempotent, non-destructive).
        return ! StockMovement::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $this->openingIdempotencyKey($business, $definition['sku']))
            ->exists();
    }

    /**
     * @param  array{sku: string, stock: int}  $definition
     */
    private function initializeStock(
        StockMovementService $stockMovements,
        Business $business,
        ProductVariant $variant,
        array $definition,
    ): void {
        $stockMovements->openingBalance($business, $variant, [
            'quantity' => $definition['stock'],
            'reason' => 'Demo catalog seed opening balance',
            'reference' => 'seed:demo:'.$definition['sku'],
            'idempotency_key' => $this->openingIdempotencyKey($business, $definition['sku']),
        ]);
    }

    private function openingIdempotencyKey(Business $business, string $sku): string
    {
        return 'demo-opening:'.$business->id.':'.$sku;
    }

    /**
     * Variant SKUs remain globally unique in schema; scope them by business id.
     */
    private function variantSkuForBusiness(Business $business, string $productSku): string
    {
        return $productSku.'-B'.$business->id.'-V1';
    }

    /**
     * @return array<string, int>
     */
    private function ensureCategories(Business $business, CategoryService $categories): array
    {
        $names = array_values(array_unique(array_column($this->definitions(), 'category')));
        $ids = [];

        foreach ($names as $name) {
            $existing = Category::query()
                ->where('business_id', $business->id)
                ->where('name', $name)
                ->first();

            if ($existing !== null) {
                if (! $existing->is_active) {
                    $categories->update($existing, ['is_active' => true]);
                }
                $ids[$name] = (int) $existing->id;

                continue;
            }

            $created = $categories->create($business, [
                'name' => $name,
                'is_active' => true,
            ]);
            $ids[$name] = (int) $created->id;
        }

        return $ids;
    }

    /**
     * @return list<array{
     *     demo_key: string,
     *     sku: string,
     *     variant_sku: string,
     *     name: string,
     *     brand: string,
     *     category: string,
     *     price: string,
     *     stock: int,
     *     description: string
     * }>
     */
    private function definitions(): array
    {
        return self::staticDefinitions();
    }

    /**
     * @return list<array{
     *     demo_key: string,
     *     sku: string,
     *     variant_sku: string,
     *     name: string,
     *     brand: string,
     *     category: string,
     *     price: string,
     *     stock: int,
     *     description: string
     * }>
     */
    private static function staticDefinitions(): array
    {
        $rows = [
            ['galaxy-a15', 'DEMO-SAM-A15', 'Samsung Galaxy A15 smartphone', 'Samsung', 'Smartphones', '59900.00', 12, 'Entry-level Samsung smartphone for everyday use.'],
            ['redmi-note-13', 'DEMO-XIA-RN13', 'Xiaomi Redmi Note 13 smartphone', 'Xiaomi', 'Smartphones', '69900.00', 8, 'Mid-range Xiaomi smartphone with a large display.'],
            ['iphone-13', 'DEMO-APL-IP13', 'Apple iPhone 13 smartphone', 'Apple', 'Smartphones', '149900.00', 5, 'Apple iPhone 13 smartphone for premium buyers.'],
            ['sony-wh-ch520', 'DEMO-SNY-CH520', 'Sony WH-CH520 wireless headphones', 'Sony', 'Audio', '15900.00', 14, 'Wireless on-ear headphones with Bluetooth connectivity.'],
            ['jbl-tune-510bt', 'DEMO-JBL-T510', 'JBL Tune 510BT headphones', 'JBL', 'Audio', '12900.00', 10, 'Lightweight wireless headphones for music and calls.'],
            ['logitech-m185', 'DEMO-LOG-M185', 'Logitech M185 wireless mouse', 'Logitech', 'Computer Accessories', '4500.00', 20, 'Compact wireless mouse for desktop and laptop use.'],
            ['logitech-k120', 'DEMO-LOG-K120', 'Logitech K120 USB keyboard', 'Logitech', 'Computer Accessories', '3900.00', 18, 'Full-size wired USB keyboard for office work.'],
            ['samsung-ssd-1tb', 'DEMO-SAM-SSD1T', 'Samsung 1TB portable SSD', 'Samsung', 'Storage & Power', '32900.00', 6, 'Portable 1TB SSD for fast file backup and transfer.'],
            ['anker-pb-20k', 'DEMO-ANK-PB20K', 'Anker 20,000mAh power bank', 'Anker', 'Storage & Power', '12500.00', 15, 'High-capacity power bank for phones and tablets.'],
            ['samsung-25w', 'DEMO-SAM-C25W', 'Samsung 25W USB-C charger', 'Samsung', 'Storage & Power', '6900.00', 16, '25W USB-C fast charger for compatible devices.'],
            ['philips-kettle', 'DEMO-PHI-KET1L', 'Philips 1L electric kettle', 'Philips', 'Home Appliances', '8900.00', 9, '1 litre electric kettle for everyday kitchen use.'],
            ['panasonic-rice', 'DEMO-PAN-RC18', 'Panasonic 1.8L rice cooker', 'Panasonic', 'Home Appliances', '14900.00', 7, '1.8 litre rice cooker suitable for family meals.'],
            ['panasonic-mw', 'DEMO-PAN-MW700', 'Panasonic 700W microwave oven', 'Panasonic', 'Home Appliances', '39900.00', 4, '700W microwave oven for reheating and simple cooking.'],
            ['samsung-washer', 'DEMO-SAM-WM7K', 'Samsung 7kg front-load washing machine', 'Samsung', 'Large Appliances', '179900.00', 3, '7kg front-load washing machine for household laundry.'],
            ['lg-fridge', 'DEMO-LG-RF260', 'LG 260L refrigerator', 'LG', 'Large Appliances', '189900.00', 2, '260 litre refrigerator for home kitchen storage.'],
            ['lg-ac-12k', 'DEMO-LG-AC12K', 'LG 12,000 BTU air conditioner', 'LG', 'Large Appliances', '219900.00', 3, '12,000 BTU air conditioner for room cooling.'],
            ['samsung-tv-43', 'DEMO-SAM-TV43', 'Samsung 43-inch 4K smart TV', 'Samsung', 'Large Appliances', '159900.00', 4, '43-inch 4K smart TV for home entertainment.'],
            ['philips-airfryer', 'DEMO-PHI-AF5L', 'Philips 5L air fryer', 'Philips', 'Home Appliances', '29900.00', 6, '5 litre air fryer for oil-reduced cooking.'],
            ['philips-blender', 'DEMO-PHI-BLND', 'Philips blender', 'Philips', 'Home Appliances', '12900.00', 8, 'Kitchen blender for smoothies and basic food prep.'],
            ['panasonic-vac', 'DEMO-PAN-VAC', 'Panasonic vacuum cleaner', 'Panasonic', 'Home Appliances', '24900.00', 5, 'Vacuum cleaner for home floor cleaning.'],
            ['generic-tshirt', 'DEMO-GEN-TSHIRT', "Men's cotton T-shirt", 'Generic', 'Fashion & Lifestyle', '2500.00', 30, 'Plain cotton T-shirt for everyday wear.'],
            ['generic-handbag', 'DEMO-GEN-HBAG', "Women's casual handbag", 'Generic', 'Fashion & Lifestyle', '4900.00', 12, 'Casual handbag for daily use.'],
            ['adidas-shoes', 'DEMO-ADI-RUN', 'Adidas running shoes', 'Adidas', 'Fashion & Lifestyle', '18900.00', 9, 'Running shoes for casual fitness and daily walking.'],
            ['generic-bottle', 'DEMO-GEN-BTL', 'Stainless steel water bottle', 'Generic', 'Fashion & Lifestyle', '1900.00', 25, 'Reusable stainless steel water bottle.'],
            ['lenovo-backpack', 'DEMO-LEN-BPK', 'Lenovo laptop backpack', 'Lenovo', 'Fashion & Lifestyle', '7900.00', 11, 'Laptop backpack with padded compartment.'],
        ];

        return array_map(static function (array $row): array {
            [$demoKey, $sku, $name, $brand, $category, $price, $stock, $blurb] = $row;

            return [
                'demo_key' => $demoKey,
                'sku' => $sku,
                'variant_sku' => '', // filled per-business at seed time
                'name' => $name,
                'brand' => $brand,
                'category' => $category,
                'price' => $price,
                'stock' => $stock,
                'description' => implode("\n", [
                    '[DEMO DATA] Fictional Sellora demo-store product for chatbot and catalog testing.',
                    '',
                    $blurb,
                    '',
                    'Brand: '.$brand,
                    'Currency: LKR (test price only — not a verified retail price).',
                ]),
            ];
        }, $rows);
    }
}
