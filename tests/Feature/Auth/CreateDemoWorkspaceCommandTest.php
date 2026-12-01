<?php

namespace Tests\Feature\Auth;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Production-safe Tenant Owner + demo workspace provisioning.
 */
class CreateDemoWorkspaceCommandTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'demo-owner@example.com';

    private const PASSWORD = 'Secret-password-1';

    public function test_creates_tenant_owner_business_membership_and_demo_catalog(): void
    {
        $exit = Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--name' => 'Demo Owner',
            '--password' => self::PASSWORD,
            '--with-demo-catalog' => true,
        ]);

        $this->assertSame(0, $exit);

        $user = User::query()->where('email', self::EMAIL)->first();
        $this->assertNotNull($user);
        $this->assertFalse($user->isPlatformAdmin());
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));

        $business = Business::query()
            ->where('slug', DemoCatalogSeeder::TEST_BUSINESS_SLUG)
            ->first();
        $this->assertNotNull($business);
        $this->assertTrue(
            app(BusinessService::class)->userHasActiveMembership($user, $business)
        );

        $this->assertSame(25, $this->demoProductCount($business));

        $galaxy = $this->demoVariant($business, 'DEMO-SAM-A15');
        $this->assertSame(12, (int) $galaxy->stock_quantity);
        $this->assertTrue(
            StockMovement::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', 'demo-opening:'.$business->id.':DEMO-SAM-A15')
                ->exists()
        );

        $this->post(route('sign-in.store'), [
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame($business->id, session(BusinessContext::SESSION_KEY));

        $this->get(route('products.index'))->assertOk();
        $this->get(route('inventory.index'))->assertOk();
        $this->get('/admin')->assertForbidden();
    }

    public function test_tenant_owner_cannot_access_foreign_business_catalog(): void
    {
        Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--password' => self::PASSWORD,
            '--with-demo-catalog' => true,
        ]);

        $foreign = app(BusinessService::class)->create([
            'name' => 'Foreign Shop',
            'slug' => 'foreign-shop',
        ]);
        app(DemoCatalogSeeder::class)->run($foreign);

        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $ownBusiness = Business::query()
            ->where('slug', DemoCatalogSeeder::TEST_BUSINESS_SLUG)
            ->firstOrFail();

        $this->post(route('sign-in.store'), [
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect(route('dashboard'));

        $this->assertSame($ownBusiness->id, session(BusinessContext::SESSION_KEY));

        $this->withSession([BusinessContext::SESSION_KEY => $foreign->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->assertFalse(
            app(BusinessService::class)->userHasActiveMembership($user, $foreign)
        );
    }

    public function test_rerun_is_idempotent_and_does_not_duplicate_stock(): void
    {
        Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--password' => self::PASSWORD,
            '--with-demo-catalog' => true,
        ]);

        $business = Business::query()
            ->where('slug', DemoCatalogSeeder::TEST_BUSINESS_SLUG)
            ->firstOrFail();

        $productsBefore = $this->demoProductCount($business);
        $movementsBefore = StockMovement::query()->where('business_id', $business->id)->count();
        $usersBefore = User::query()->where('email', self::EMAIL)->count();
        $membershipsBefore = $business->memberships()->count();
        $galaxyQty = (int) $this->demoVariant($business, 'DEMO-SAM-A15')->stock_quantity;

        $exit = Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--password' => self::PASSWORD,
            '--with-demo-catalog' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame(1, User::query()->where('email', self::EMAIL)->count());
        $this->assertSame($usersBefore, User::query()->where('email', self::EMAIL)->count());
        $this->assertSame(1, Business::query()->where('slug', DemoCatalogSeeder::TEST_BUSINESS_SLUG)->count());
        $this->assertSame($membershipsBefore, $business->fresh()->memberships()->count());
        $this->assertSame($productsBefore, $this->demoProductCount($business));
        $this->assertSame($movementsBefore, StockMovement::query()->where('business_id', $business->id)->count());
        $this->assertSame($galaxyQty, (int) $this->demoVariant($business, 'DEMO-SAM-A15')->stock_quantity);
    }

    public function test_catalog_seed_outside_safe_env_requires_confirm_flag(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $blocked = Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--password' => self::PASSWORD,
            '--with-demo-catalog' => true,
        ]);

        $this->assertSame(1, $blocked);
        $this->assertStringContainsString('--confirm-demo-seed', Artisan::output());
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);

        $ok = Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--password' => self::PASSWORD,
            '--with-demo-catalog' => true,
            '--confirm-demo-seed' => true,
        ]);

        $this->assertSame(0, $ok);
        $business = Business::query()
            ->where('slug', DemoCatalogSeeder::TEST_BUSINESS_SLUG)
            ->firstOrFail();
        $this->assertSame(25, $this->demoProductCount($business));
    }

    public function test_does_not_grant_platform_admin_and_platform_admin_command_remains_separate(): void
    {
        Artisan::call('sellora:create-demo-workspace', [
            'email' => self::EMAIL,
            '--password' => self::PASSWORD,
        ]);

        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $this->assertFalse($user->isPlatformAdmin());

        $this->post(route('admin.sign-in.store'), [
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_password_from_environment_variable_is_accepted_without_echo(): void
    {
        putenv('SELLORA_DEMO_WORKSPACE_PASSWORD='.self::PASSWORD);
        $_ENV['SELLORA_DEMO_WORKSPACE_PASSWORD'] = self::PASSWORD;
        $_SERVER['SELLORA_DEMO_WORKSPACE_PASSWORD'] = self::PASSWORD;

        try {
            $exit = Artisan::call('sellora:create-demo-workspace', [
                'email' => 'env-owner@example.com',
                '--name' => 'Env Owner',
            ]);

            $this->assertSame(0, $exit);
            $output = Artisan::output();
            $this->assertStringNotContainsString(self::PASSWORD, $output);

            $user = User::query()->where('email', 'env-owner@example.com')->first();
            $this->assertNotNull($user);
            $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        } finally {
            putenv('SELLORA_DEMO_WORKSPACE_PASSWORD');
            unset($_ENV['SELLORA_DEMO_WORKSPACE_PASSWORD'], $_SERVER['SELLORA_DEMO_WORKSPACE_PASSWORD']);
        }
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
