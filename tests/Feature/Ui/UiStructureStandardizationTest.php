<?php

namespace Tests\Feature\Ui;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Task 24 — UI structure standardization contracts (markup / empty states / confirm wiring).
 *
 * Keyboard focus trapping for dialogs remains browser-manual (see AccessibilityPrimitivesTest).
 */
class UiStructureStandardizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_action_wraps_dialog_and_preserves_post_form(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-ui.confirm-action
                name="deactivate-demo"
                title="Deactivate item?"
                description="Kept for history."
                action="/demo/deactivate"
                confirm-label="Deactivate"
            >
                <x-slot:trigger>
                    <button type="button">Deactivate</button>
                </x-slot:trigger>
                Deactivate this item?
            </x-ui.confirm-action>
        BLADE);

        $this->assertStringContainsString('x-data="dialog()"', $html);
        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-labelledby="deactivate-demo-title"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('action="/demo/deactivate"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('data-dialog-initial-focus', $html);
        $this->assertStringContainsString('dataset.submitting', $html);
        $this->assertStringContainsString('x-bind:disabled="submitting"', $html);
        $this->assertStringContainsString('x-on:click="hide()"', $html);
        $this->assertStringNotContainsString('onsubmit="return confirm', $html);
    }

    public function test_customer_list_distinguishes_empty_catalog_from_empty_search(): void
    {
        [$user, $business] = $this->memberWithBusiness('Empty Search Co', 'empty-search-co');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('No customers yet', false)
            ->assertSee('Create a customer record for this business.', false)
            ->assertDontSee('No customers match this search.', false);

        Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Known Customer',
            'phone' => '0770000001',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('customers.index', ['q' => 'NoSuchCustomerZZZ']))
            ->assertOk()
            ->assertSee('No customers found', false)
            ->assertSee('No customers match this search.', false)
            ->assertDontSee('No customers yet', false)
            ->assertDontSee('Known Customer', false);
    }

    public function test_product_category_and_inventory_empty_search_messaging(): void
    {
        [$user, $business] = $this->memberWithBusiness('Catalog Search Co', 'catalog-search-co');

        Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Known Product',
            'sku' => 'KNOWN-001',
            'is_active' => true,
        ]);

        Category::query()->create([
            'business_id' => $business->id,
            'name' => 'Known Category',
            'is_active' => true,
        ]);

        $product = Product::query()->where('sku', 'KNOWN-001')->firstOrFail();
        ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'Default',
            'sku' => 'KNOWN-001-V1',
            'price' => '100.00',
            'cost_price' => '50.00',
            'is_available' => true,
        ]);

        $session = [BusinessContext::SESSION_KEY => $business->id];

        $this->actingAs($user)
            ->withSession($session)
            ->get(route('products.index', ['q' => 'NoSuchProductZZZ']))
            ->assertOk()
            ->assertSee('No products found', false)
            ->assertSee('No products match this search.', false);

        $this->actingAs($user)
            ->withSession($session)
            ->get(route('categories.index', ['q' => 'NoSuchCategoryZZZ']))
            ->assertOk()
            ->assertSee('No categories found', false)
            ->assertSee('No categories match this search.', false);

        $this->actingAs($user)
            ->withSession($session)
            ->get(route('inventory.index', ['q' => 'NoSuchSkuZZZ']))
            ->assertOk()
            ->assertSee('No stock rows found', false)
            ->assertSee('No variants match this search.', false);
    }

    public function test_customer_edit_uses_confirm_dialog_not_native_confirm(): void
    {
        [$user, $business] = $this->memberWithBusiness('Confirm Co', 'confirm-co');
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Dialog Customer',
            'phone' => '0770000002',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('customers.edit', $customer))
            ->assertOk()
            ->assertSee('x-data="dialog()"', false)
            ->assertSee('Deactivate customer?', false)
            ->assertSee(route('customers.deactivate', $customer), false)
            ->assertDontSee('onsubmit="return confirm', false)
            ->assertSee('max-w-3xl', false);
    }

    public function test_admin_directory_status_actions_use_confirm_dialog(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Admin Dialog Co',
            'slug' => 'admin-dialog-co',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.businesses.index'))
            ->assertOk()
            ->assertSee('text-page-title', false)
            ->assertSee('Tenant business directory', false)
            ->assertSee('x-data="dialog()"', false)
            ->assertSee('Deactivate business account?', false)
            ->assertSee(route('admin.businesses.deactivate', $business), false)
            ->assertDontSee('onsubmit="return confirm', false);

        app(BusinessService::class)->deactivate($business);

        $this->actingAs($admin)
            ->get(route('admin.businesses.index'))
            ->assertOk()
            ->assertSee('Activate business account?', false)
            ->assertSee(route('admin.businesses.activate', $business), false);
    }

    public function test_conversations_send_uses_shared_button_component(): void
    {
        [$user, $business] = $this->memberWithBusiness('Chat UI Co', 'chat-ui-co');

        $html = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('conversations.proof'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('x-bind:disabled="booting || conversationId === null || sending || input.trim() === \'\'"', $html);
        $this->assertStringContainsString('bg-primary-600', $html);
        $this->assertStringContainsString('x-text="sending ? \'Sending…\' : \'Send\'"', $html);
        $this->assertStringContainsString('role="log"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('x-cloak', $html);
    }

    public function test_admin_directory_distinguishes_empty_registry_from_empty_search(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.businesses.index'))
            ->assertOk()
            ->assertSee('No businesses yet', false)
            ->assertSee('No tenant businesses have been registered yet.', false)
            ->assertDontSee('No businesses match this search.', false);

        app(BusinessService::class)->create([
            'name' => 'Searchable Admin Co',
            'slug' => 'searchable-admin-co',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.businesses.index', ['q' => 'NoSuchBusinessZZZ']))
            ->assertOk()
            ->assertSee('No businesses found', false)
            ->assertSee('No businesses match this search.', false)
            ->assertDontSee('No businesses yet', false);
    }

    public function test_order_show_renders_money_without_float_cast_artifact(): void
    {
        [$user, $business] = $this->memberWithBusiness('Money UI Co', 'money-ui-co');
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Money Product',
            'sku' => 'MONEY-001',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'Default',
            'sku' => 'MONEY-001-V1',
            'price' => '12.10',
            'cost_price' => '5.00',
            'is_available' => true,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('orders.store'), [
                'idempotency_key' => 'money-ui-order',
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $order = Order::query()->firstOrFail();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('LKR 12.10', false);
    }

    public function test_order_create_uses_form_primitives_for_line_controls(): void
    {
        [$user, $business] = $this->memberWithBusiness('Order UI Co', 'order-ui-co');
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Order Product',
            'sku' => 'ORD-001',
            'is_active' => true,
        ]);
        ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'Default',
            'sku' => 'ORD-001-V1',
            'price' => '250.00',
            'cost_price' => '100.00',
            'is_available' => true,
        ]);

        $html = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('orders.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString("x-model=\"line.product_variant_id\"", $html);
        $this->assertStringContainsString('x-model.number="line.quantity"', $html);
        $this->assertStringContainsString('focus-visible:outline-primary-600', $html);
        $this->assertStringNotContainsString('class="w-full rounded-md border border-border bg-surface px-3 py-2 text-sm"', $html);
    }

    public function test_danger_button_uses_semantic_danger_hover_tokens(): void
    {
        $html = Blade::render('<x-ui.button variant="danger">Delete</x-ui.button>');

        $this->assertStringContainsString('bg-danger', $html);
        $this->assertStringContainsString('hover:bg-danger/90', $html);
        $this->assertStringNotContainsString('hover:bg-red-700', $html);
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return [$user, $business];
    }
}
