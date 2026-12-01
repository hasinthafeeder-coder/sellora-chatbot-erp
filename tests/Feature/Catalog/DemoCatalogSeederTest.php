<?php

namespace Tests\Feature\Catalog;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Actions\CreateProposedOrderAction;
use App\Domain\Chatbot\Services\SalesContextService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Services\OrderProposalValidator;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductCatalogService;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\ConfiguresSelloraPostgresTestingDatabase;
use Tests\TestCase;

/**
 * Demo catalog seed safety + chatbot catalog / proposal boundary checks.
 */
class DemoCatalogSeederTest extends TestCase
{
    use ConfiguresSelloraPostgresTestingDatabase;
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    protected function setUp(): void
    {
        $this->prepareSelloraTestingDatabase();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreSelloraTestingDatabaseEnv();
    }

    public function test_seeds_exactly_twenty_five_demo_products_for_explicit_business(): void
    {
        $business = $this->makeTestCatalogBusiness();

        $result = app(DemoCatalogSeeder::class)->run($business);

        $this->assertSame(25, $result['created']);
        $this->assertSame(0, $result['already_present']);
        $this->assertSame(25, $result['stock_initialized']);
        $this->assertSame(25, $result['final_demo_product_count']);
        $this->assertSame(25, $this->demoProductCount($business));
        $this->assertSame(25, count(DemoCatalogSeeder::demoSkus()));

        $galaxy = Product::query()
            ->where('business_id', $business->id)
            ->where('sku', 'DEMO-SAM-A15')
            ->with('variants')
            ->first();

        $this->assertNotNull($galaxy);
        $this->assertSame('Samsung Galaxy A15 smartphone', $galaxy->name);
        $this->assertTrue($galaxy->is_active);
        $this->assertSame('59900.00', (string) $galaxy->variants->first()->price);
        $this->assertSame(12, (int) $galaxy->variants->first()->stock_quantity);
        $this->assertTrue((bool) $galaxy->variants->first()->is_available);
        $this->assertTrue(data_get($galaxy->variants->first()->attributes, DemoCatalogSeeder::DEMO_MARKER));
    }

    public function test_second_run_is_idempotent_and_does_not_reset_stock_or_non_demo_products(): void
    {
        $business = $this->makeTestCatalogBusiness();
        app(DemoCatalogSeeder::class)->run($business);

        $manual = app(ProductCatalogService::class)->create($business, [
            'name' => 'Manual Non-Demo Item',
            'sku' => 'MANUAL-KEEP-ME',
            'description' => 'Should not be touched',
            'is_active' => true,
            'selling_price' => '100.00',
        ]);
        $manualVariant = $manual->variants()->first();
        app(StockMovementService::class)->openingBalance($business, $manualVariant, [
            'quantity' => 3,
            'idempotency_key' => 'manual-open-1',
        ]);

        $galaxy = $this->demoVariant($business, 'DEMO-SAM-A15');
        app(StockMovementService::class)->issue($business, $galaxy, [
            'quantity' => 2,
            'reason' => 'Manual pick for idempotency test',
            'idempotency_key' => 'manual-issue-galaxy',
        ]);
        $this->assertSame(10, (int) $galaxy->fresh()->stock_quantity);

        $movementsBefore = StockMovement::query()->where('business_id', $business->id)->count();
        $productCountBefore = Product::query()->where('business_id', $business->id)->count();

        $second = app(DemoCatalogSeeder::class)->run($business);

        $this->assertSame(0, $second['created']);
        $this->assertSame(25, $second['already_present']);
        $this->assertSame(0, $second['stock_initialized']);
        $this->assertSame(25, $second['stock_skipped']);
        $this->assertSame(25, $second['final_demo_product_count']);
        $this->assertSame(10, (int) $galaxy->fresh()->stock_quantity);
        $this->assertSame(3, (int) $manualVariant->fresh()->stock_quantity);
        $this->assertSame('Manual Non-Demo Item', $manual->fresh()->name);
        $this->assertSame($productCountBefore, Product::query()->where('business_id', $business->id)->count());
        $this->assertSame($movementsBefore, StockMovement::query()->where('business_id', $business->id)->count());
        $this->assertSame(26, Product::query()->where('business_id', $business->id)->count());
    }

    public function test_sales_context_lookup_search_stock_and_cross_tenant_isolation(): void
    {
        $business = $this->makeTestCatalogBusiness();
        $other = app(BusinessService::class)->create([
            'name' => 'Other Shop',
            'slug' => 'other-shop',
        ]);
        app(DemoCatalogSeeder::class)->run($business);

        $context = app(SalesContextService::class)->buildForBusiness($business)->toArray();
        $otherContext = app(SalesContextService::class)->buildForBusiness($other)->toArray();

        $this->assertCount(25, $context['products']);
        $this->assertCount(0, $otherContext['products']);

        $names = collect($context['products'])->pluck('name');
        $this->assertTrue($names->contains(fn (string $name) => str_contains($name, 'Galaxy A15')));
        $this->assertTrue($names->contains(fn (string $name) => str_contains(strtolower($name), 'headphones')));

        $galaxy = collect($context['products'])->first(
            fn (array $product): bool => $product['sku'] === 'DEMO-SAM-A15'
        );
        $this->assertNotNull($galaxy);
        $this->assertSame('59900.00', $galaxy['variants'][0]['price']);
        $this->assertSame(12, $galaxy['variants'][0]['stock_quantity']);
        $this->assertTrue($galaxy['variants'][0]['is_available']);

        $anker = collect($context['products'])->first(
            fn (array $product): bool => $product['sku'] === 'DEMO-ANK-PB20K'
        );
        $this->assertSame(15, $anker['variants'][0]['stock_quantity']);

        $prompt = app(SalesContextService::class)->toPromptContext($business);
        $this->assertStringContainsString('Samsung Galaxy A15 smartphone', $prompt);
        $this->assertStringContainsString('DEMO-SAM-A15', $prompt);
        $this->assertStringContainsString('59900.00', $prompt);
        $this->assertStringContainsString('Anker 20,000mAh power bank', $prompt);
        $this->assertStringNotContainsString('Other Shop', $prompt);

        $search = app(ProductCatalogService::class)->paginateForBusiness($business, 'wireless headphones', 50);
        $this->assertGreaterThanOrEqual(1, $search->total());
        $this->assertTrue(
            collect($search->items())->contains(
                fn (Product $product): bool => str_contains(strtolower($product->name), 'headphones')
            )
        );

        $partial = app(ProductCatalogService::class)->paginateForBusiness($business, 'Galaxy', 50);
        $this->assertSame(1, $partial->total());
        $this->assertSame('DEMO-SAM-A15', $partial->items()[0]->sku);
    }

    public function test_out_of_stock_and_over_quantity_proposal_behaviour(): void
    {
        $user = User::factory()->create();
        $business = $this->makeTestCatalogBusiness();
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
        app(DemoCatalogSeeder::class)->run($business);

        $oosProduct = app(ProductCatalogService::class)->create($business, [
            'name' => 'Demo Out Of Stock Probe',
            'sku' => 'DEMO-OOS-PROBE',
            'description' => '[DEMO DATA] Temporary OOS probe',
            'is_active' => true,
            'selling_price' => '1000.00',
            'variant_sku' => 'DEMO-OOS-PROBE-V1',
        ]);
        $oosVariant = $oosProduct->variants()->firstOrFail();
        $oosVariant->attributes = [DemoCatalogSeeder::DEMO_MARKER => true];
        $oosVariant->is_available = false;
        $oosVariant->save();
        $this->assertSame(0, (int) $oosVariant->fresh()->stock_quantity);

        $context = app(SalesContextService::class)->buildForBusiness($business)->toArray();
        $oos = collect($context['products'])->first(
            fn (array $product): bool => $product['sku'] === 'DEMO-OOS-PROBE'
        );
        $this->assertNotNull($oos);
        $this->assertSame(0, $oos['variants'][0]['stock_quantity']);
        $this->assertFalse($oos['variants'][0]['is_available']);

        $prompt = app(SalesContextService::class)->toPromptContext($business);
        $this->assertStringContainsString('status=unavailable', $prompt);
        $this->assertStringContainsString('stock=0', $prompt);

        $unavailableProposal = app(OrderProposalValidator::class)->validate($business, [
            'items' => [
                ['product_variant_id' => $oosVariant->id, 'quantity' => 1],
            ],
        ]);
        $this->assertFalse($unavailableProposal->isValid());
        $this->assertContains(
            'Unavailable variants cannot be added to a new order.',
            $unavailableProposal->errors()
        );

        $anker = $this->demoVariant($business, 'DEMO-ANK-PB20K');
        $this->assertSame(15, (int) $anker->stock_quantity);

        // Proposal validation does not hard-block over-stock qty (Task 32 confirmation does).
        // Creating a proposed order must not deduct stock.
        $order = app(CreateProposedOrderAction::class)->handle($business, [
            'items' => [
                ['product_variant_id' => $anker->id, 'quantity' => 20],
            ],
            'customer_name' => 'Demo Tester',
            'idempotency_key' => 'demo-overstock-proposal',
        ], $user);

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('250000.00', $order->total);
        $this->assertSame(15, (int) $anker->fresh()->stock_quantity);
        $this->assertNotSame('confirmed', $order->status->value);

        $valid = app(CreateProposedOrderAction::class)->handle($business, [
            'items' => [
                ['product_variant_id' => $anker->id, 'quantity' => 2],
            ],
            'customer_name' => 'Demo Tester',
            'idempotency_key' => 'demo-instock-proposal',
        ], $user);

        $this->assertSame(OrderStatus::Proposed, $valid->status);
        $this->assertSame('25000.00', $valid->total);
        $this->assertSame(15, (int) $anker->fresh()->stock_quantity);
    }

    public function test_cross_tenant_variant_cannot_be_proposed(): void
    {
        $businessA = $this->makeTestCatalogBusiness();
        $businessB = app(BusinessService::class)->create([
            'name' => 'Foreign Shop',
            'slug' => 'foreign-shop',
        ]);
        app(DemoCatalogSeeder::class)->run($businessA);

        $variant = $this->demoVariant($businessA, 'DEMO-SAM-A15');

        $result = app(OrderProposalValidator::class)->validate($businessB, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
        ]);

        $this->assertFalse($result->isValid());
        $this->assertContains('Variant does not belong to this business.', $result->errors());
    }

    public function test_artisan_command_requires_explicit_business_and_prints_summary(): void
    {
        $business = $this->makeTestCatalogBusiness();

        $missing = Artisan::call('sellora:seed-demo-catalog');
        $this->assertSame(1, $missing);
        $this->assertStringContainsString('--business=', Artisan::output());

        $bad = Artisan::call('sellora:seed-demo-catalog', [
            '--business' => 'does-not-exist',
        ]);
        $this->assertSame(1, $bad);
        $this->assertStringContainsString('No business matched', Artisan::output());

        $ok = Artisan::call('sellora:seed-demo-catalog', [
            '--business' => DemoCatalogSeeder::TEST_BUSINESS_SLUG,
        ]);
        $this->assertSame(0, $ok);
        $output = Artisan::output();
        $this->assertStringContainsString('Created', $output);
        $this->assertStringContainsString('25', $output);
        $this->assertSame(25, $this->demoProductCount($business));

        $foreign = app(BusinessService::class)->create([
            'name' => 'Prod-Like Shop',
            'slug' => 'prod-like-shop',
        ]);
        $blocked = Artisan::call('sellora:seed-demo-catalog', [
            '--business' => 'prod-like-shop',
        ]);
        $this->assertSame(1, $blocked);
        $this->assertStringContainsString('--confirm-demo-seed', Artisan::output());
        $this->assertSame(0, $this->demoProductCount($foreign));

        $confirmed = Artisan::call('sellora:seed-demo-catalog', [
            '--business' => 'prod-like-shop',
            '--confirm-demo-seed' => true,
        ]);
        $this->assertSame(0, $confirmed);
        $this->assertSame(25, $this->demoProductCount($foreign));
    }

    public function test_seeder_without_business_argument_fails_safely(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires an explicit Business');

        app(DemoCatalogSeeder::class)->run(null);
    }

    private function makeTestCatalogBusiness(): Business
    {
        return app(BusinessService::class)->create([
            'name' => 'Test Catalog Business',
            'slug' => DemoCatalogSeeder::TEST_BUSINESS_SLUG,
        ]);
    }

    private function demoProductCount(Business $business): int
    {
        return Product::query()
            ->where('business_id', $business->id)
            ->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')
            ->count();
    }

    private function demoVariant(Business $business, string $productSku): ProductVariant
    {
        $product = Product::query()
            ->where('business_id', $business->id)
            ->where('sku', $productSku)
            ->with('variants')
            ->firstOrFail();

        return $product->variants->firstOrFail();
    }
}
