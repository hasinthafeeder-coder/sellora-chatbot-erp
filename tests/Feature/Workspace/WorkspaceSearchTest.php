<?php

namespace Tests\Feature\Workspace;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkspaceSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_search(): void
    {
        $this->getJson(route('workspace.search', ['q' => 'abc']))->assertUnauthorized();
    }

    public function test_user_without_business_context_is_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson(route('workspace.search', ['q' => 'abc']))
            ->assertForbidden();
    }

    public function test_empty_and_too_short_queries_return_no_groups(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->product($business, 'Blue Widget', 'BW-1');

        foreach ([null, '', '   ', 'b'] as $q) {
            $this->searchAs($user, $business, $q)
                ->assertOk()
                ->assertExactJson(['query' => trim((string) $q), 'groups' => [], 'total' => 0]);
        }
    }

    public function test_finds_product_by_name_and_sku_in_tenant(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $product = $this->product($business, 'Blue Widget', 'BW-100');

        $byName = $this->searchAs($user, $business, 'widget')->assertOk();
        $byName->assertJsonPath('groups.0.key', 'products')
            ->assertJsonPath('groups.0.items.0.id', $product->id)
            ->assertJsonPath('groups.0.items.0.title', 'Blue Widget')
            ->assertJsonPath('groups.0.items.0.url', route('products.edit', $product, false));

        $this->searchAs($user, $business, 'bw-100')
            ->assertOk()
            ->assertJsonPath('groups.0.items.0.id', $product->id);
    }

    public function test_finds_customer_by_name_and_phone_in_tenant(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->customer($business, 'Nimal Perera', '0771234567');

        $this->searchAs($user, $business, 'nimal')
            ->assertOk()
            ->assertJsonPath('groups.0.key', 'customers')
            ->assertJsonPath('groups.0.items.0.id', $customer->id)
            ->assertJsonPath('groups.0.items.0.url', route('customers.edit', $customer, false));

        $this->searchAs($user, $business, '77123')
            ->assertOk()
            ->assertJsonPath('groups.0.items.0.id', $customer->id);
    }

    public function test_finds_orders_by_id_and_customer_name_and_conversations_by_customer(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $order = $this->order($business, 'Kamal Silva');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
            'customer_name' => 'Kamal Silva',
            'customer_phone' => '0712223334',
        ]);

        $response = $this->searchAs($user, $business, 'kamal')->assertOk();
        $groups = collect($response->json('groups'))->keyBy('key');

        $this->assertSame($order->id, $groups['orders']['items'][0]['id']);
        $this->assertSame(route('orders.show', $order, false), $groups['orders']['items'][0]['url']);
        $this->assertSame($conversation->id, $groups['conversations']['items'][0]['id']);
        $this->assertSame(
            route('conversations.show', $conversation, false),
            $groups['conversations']['items'][0]['url'],
        );

        $this->searchAs($user, $business, '#'.$order->id)
            ->assertOk()
            ->assertJsonPath('groups.0.key', 'orders')
            ->assertJsonPath('groups.0.items.0.id', $order->id);
    }

    public function test_does_not_return_other_tenant_records(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $this->product($businessA, 'Shared Gadget A', 'SG-A');
        $this->product($businessB, 'Shared Gadget B', 'SG-B');
        $this->customer($businessB, 'Shared Customer B', '0700000002');
        $orderB = $this->order($businessB, 'Shared Buyer B');
        Conversation::query()->create([
            'business_id' => $businessB->id,
            'channel' => 'web',
            'status' => 'ai_handling',
            'customer_name' => 'Shared Chatter B',
        ]);

        $response = $this->searchAs($userA, $businessA, 'shared')->assertOk();

        $response->assertJsonCount(1, 'groups')
            ->assertJsonPath('groups.0.key', 'products')
            ->assertJsonCount(1, 'groups.0.items')
            ->assertJsonPath('groups.0.items.0.title', 'Shared Gadget A');
        $this->assertStringNotContainsString('Shared Gadget B', $response->getContent());
        $this->assertStringNotContainsString('Shared Customer B', $response->getContent());
        $this->assertStringNotContainsString('Shared Buyer B', $response->getContent());
        $this->assertStringNotContainsString('Shared Chatter B', $response->getContent());

        // Order id from another tenant must not resolve either.
        $this->searchAs($userA, $businessA, (string) $orderB->id)
            ->assertOk()
            ->assertJsonPath('total', 0);
    }

    public function test_forged_business_selection_and_client_business_id_do_not_widen_scope(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->product($businessB, 'Secret Gizmo', 'SGZ');

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->getJson(route('workspace.search', ['q' => 'gizmo']))
            ->assertForbidden();

        // A foreign business id hint is rejected by BusinessContext, never honoured.
        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->getJson(route('workspace.search', ['q' => 'gizmo', 'business_id' => $businessB->id]))
            ->assertForbidden();

        // A hint matching the real membership does not widen scope.
        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->getJson(route('workspace.search', ['q' => 'gizmo', 'business_id' => $businessA->id]))
            ->assertOk()
            ->assertJsonPath('total', 0);
    }

    public function test_does_not_return_conversation_message_bodies(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
            'customer_name' => 'Ruwan Jay',
        ]);
        Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'user',
            'visibility' => MessageVisibility::Customer,
            'content' => 'my-secret-message-token-42',
        ]);

        $this->searchAs($user, $business, 'secret-message-token')
            ->assertOk()
            ->assertJsonPath('total', 0);

        $response = $this->searchAs($user, $business, 'ruwan')->assertOk();
        $response->assertJsonPath('groups.0.key', 'conversations');
        $this->assertStringNotContainsString('my-secret-message-token-42', $response->getContent());
    }

    public function test_like_wildcards_are_treated_literally(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->product($business, 'Plain Item', 'PLAIN-1');
        $literal = $this->product($business, '50% Off Item', 'PCT-1');

        foreach (['%%', '__', '!!'] as $q) {
            $this->searchAs($user, $business, $q)->assertOk()->assertJsonPath('total', 0);
        }

        $this->searchAs($user, $business, '50% off')
            ->assertOk()
            ->assertJsonCount(1, 'groups.0.items')
            ->assertJsonPath('groups.0.items.0.id', $literal->id);
    }

    public function test_results_per_group_are_limited(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        foreach (range(1, 12) as $i) {
            $this->product($business, "Bulk Product {$i}", "BULK-{$i}");
        }

        $this->searchAs($user, $business, 'bulk')
            ->assertOk()
            ->assertJsonCount(6, 'groups.0.items');
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => $name, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return [$user, $business];
    }

    private function searchAs(User $user, Business $business, ?string $q)
    {
        return $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->getJson(route('workspace.search', $q === null ? [] : ['q' => $q]));
    }

    private function product(Business $business, string $name, string $sku): Product
    {
        return Product::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'sku' => $sku,
            'description' => null,
            'is_active' => true,
        ]);
    }

    private function customer(Business $business, string $name, ?string $phone): Customer
    {
        return Customer::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => true,
        ]);
    }

    private function order(Business $business, string $customerName): Order
    {
        return Order::query()->create([
            'business_id' => $business->id,
            'status' => OrderStatus::Draft,
            'currency' => 'LKR',
            'subtotal' => Money::of('100.00'),
            'total' => Money::of('100.00'),
            'customer_name' => $customerName,
        ]);
    }
}
