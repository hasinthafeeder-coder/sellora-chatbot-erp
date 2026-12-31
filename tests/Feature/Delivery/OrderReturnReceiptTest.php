<?php

namespace Tests\Feature\Delivery;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Models\OrderReturnReceipt;
use App\Domain\Delivery\Services\OrderDeliveryService;
use App\Domain\Delivery\Services\OrderReturnReceiptService;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderLifecycleEvent;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderReturnReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_delivery_still_does_not_restock(): void
    {
        $s = $this->scenario();
        $stockBefore = $this->stockOf($s['variants'][0]);

        $this->failDelivery($s, [2, 1]);

        $this->assertSame($stockBefore, $this->stockOf($s['variants'][0]));
        $this->assertSame(0, OrderReturnReceipt::query()->count());
        $this->assertSame(OrderStatus::Confirmed, $s['order']->fresh()->status);
    }

    public function test_sellable_return_receipt_restocks_only_approved_units(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $outcome = $this->failDelivery($s, [2, 0]);
        $stockBefore = $this->stockOf($s['variants'][0]);
        $movementsBefore = StockMovement::query()->count();
        $totalBefore = (string) $s['order']->total;
        $dueBefore = app(OrderPaymentService::class)->outstandingAmount($s['order']);

        $this->asMember($s)
            ->post(route('orders.return-receipts.store', [$s['order'], $outcome->id]), $this->receiptForm($a, 2, 1))
            ->assertRedirect(route('orders.show', $s['order']))
            ->assertSessionHas('success');

        $item = $a->fresh();
        $this->assertSame(2, (int) $item->returned_quantity);
        $this->assertSame(1, (int) $item->sellable_returned_quantity);
        $this->assertSame(2, (int) $item->failed_delivery_quantity);
        $this->assertSame($stockBefore + 1, $this->stockOf($s['variants'][0]));
        $this->assertSame($movementsBefore + 1, StockMovement::query()->count());
        $this->assertSame(StockMovementType::Receipt, StockMovement::query()->latest('id')->first()?->movement_type);
        $this->assertSame(OrderStatus::Confirmed, $s['order']->fresh()->status);
        $this->assertSame($totalBefore, (string) $s['order']->fresh()->total);
        $this->assertSame($dueBefore, app(OrderPaymentService::class)->outstandingAmount($s['order']->fresh()));
        $this->assertSame(OrderPaymentState::Unpaid, $s['order']->fresh()->paymentState());

        $receipt = OrderReturnReceipt::query()->sole();
        $this->assertSame($s['user']->id, $receipt->recorded_by_user_id);
        $this->assertSame($outcome->id, $receipt->order_delivery_outcome_id);
        $this->assertSame(1, OrderLifecycleEvent::query()->where('event_type', OrderLifecycleEventType::ReturnReceived->value)->count());
        $this->assertTrue(SecurityAuditEvent::query()->where('event_type', 'order.return_received')->exists());
    }

    public function test_unsellable_received_goods_are_recorded_without_restock(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $outcome = $this->failDelivery($s, [2, 0]);
        $stockBefore = $this->stockOf($s['variants'][0]);
        $movementsBefore = StockMovement::query()->count();

        app(OrderReturnReceiptService::class)->receive($s['business'], $s['order'], $s['user'], $outcome->id, [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 2, 'sellable_quantity' => 0]],
            'reason' => 'Damaged in transit',
            'idempotency_key' => 'return-unsellable',
        ]);

        $this->assertSame(2, (int) $a->fresh()->returned_quantity);
        $this->assertSame(0, (int) $a->fresh()->sellable_returned_quantity);
        $this->assertSame($stockBefore, $this->stockOf($s['variants'][0]));
        $this->assertSame($movementsBefore, StockMovement::query()->count());
    }

    public function test_return_receipt_is_idempotent_and_rejects_over_receive_and_refunds(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $outcome = $this->failDelivery($s, [2, 0]);
        $service = app(OrderReturnReceiptService::class);
        $input = [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 1, 'sellable_quantity' => 1]],
            'reason' => 'Courier returned the parcel',
            'idempotency_key' => 'return-1',
        ];

        $first = $service->receive($s['business'], $s['order'], $s['user'], $outcome->id, $input);
        $replay = $service->receive($s['business'], $s['order'], $s['user'], $outcome->id, $input);
        $this->assertSame($first->id, $replay->id);
        $this->assertSame(1, OrderReturnReceipt::query()->count());
        $this->assertSame(1, (int) $a->fresh()->sellable_returned_quantity);

        $this->assertReceiptError('idempotency_conflict', fn () => $service->receive($s['business'], $s['order'], $s['user'], $outcome->id, [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 2, 'sellable_quantity' => 2]],
            'reason' => 'Courier returned the parcel',
            'idempotency_key' => 'return-1',
        ]));
        $this->assertReceiptError('quantity_exceeds_failed', fn () => $service->receive($s['business'], $s['order'], $s['user'], $outcome->id, [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 2, 'sellable_quantity' => 2]],
            'reason' => 'Too many',
        ]));
        $this->assertReceiptError('sellable_exceeds_received', fn () => $service->receive($s['business'], $s['order'], $s['user'], $outcome->id, [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 1, 'sellable_quantity' => 2]],
            'reason' => 'Bad condition split',
        ]));
        $this->assertReceiptError('financial_adjustment_not_supported', fn () => $service->receive($s['business'], $s['order'], $s['user'], $outcome->id, [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 1, 'sellable_quantity' => 1]],
            'reason' => 'Refund attempt',
            'refund' => '1',
        ]));

        $this->asMember($s)
            ->post(route('orders.return-receipts.store', [$s['order'], $outcome->id]), $this->receiptForm($a, 1, 1) + ['cancel_order' => '1'])
            ->assertSessionHasErrors('cancel_order');
    }

    public function test_returned_units_cannot_be_redelivered_and_the_failed_outcome_cannot_be_voided(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $outcome = $this->failDelivery($s, [2, 0]);

        app(OrderReturnReceiptService::class)->receive($s['business'], $s['order'], $s['user'], $outcome->id, [
            'lines' => [['order_item_id' => $a->id, 'received_quantity' => 1, 'sellable_quantity' => 1]],
            'reason' => 'One unit came back',
        ]);

        $this->assertReceiptError('quantity_exceeds_failed', fn () => app(OrderDeliveryService::class)->recordRedelivery(
            $s['business'],
            $s['order'],
            $s['user'],
            $outcome->id,
            ['lines' => [['order_item_id' => $a->id, 'quantity' => 2]], 'occurred_at' => now(), 'reason' => 'Try both'],
        ));

        $this->assertReceiptError('void_returns_first', fn () => app(OrderDeliveryService::class)->voidOutcome(
            $s['business'],
            $s['order'],
            $s['user'],
            $outcome->id,
            ['reason' => 'Cannot void after return'],
        ));

        app(OrderDeliveryService::class)->recordRedelivery(
            $s['business'],
            $s['order'],
            $s['user'],
            $outcome->id,
            ['lines' => [['order_item_id' => $a->id, 'quantity' => 1]], 'occurred_at' => now(), 'reason' => 'Customer collected remaining unit'],
        );

        $this->assertSame(1, (int) $a->fresh()->delivered_quantity);
        $this->assertSame(1, (int) $a->fresh()->failed_delivery_quantity);
        $this->assertSame(1, (int) $a->fresh()->returned_quantity);
    }

    public function test_tenant_a_cannot_record_a_return_on_tenant_b(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');
        [$a] = $this->items($s);
        $outcome = $this->failDelivery($s, [2, 0]);
        $stockBefore = $this->stockOf($s['variants'][0]);

        $this->asMember($other)
            ->post(route('orders.return-receipts.store', [$s['order'], $outcome->id]), $this->receiptForm($a, 1, 1))
            ->assertForbidden();

        [$otherA] = $this->items($other);
        $this->assertReceiptError('outcome_not_found', fn () => app(OrderReturnReceiptService::class)->receive(
            $s['business'],
            $s['order'],
            $s['user'],
            (int) $this->failDelivery($other, [2, 0])->id,
            [
                'lines' => [['order_item_id' => $a->id, 'received_quantity' => 1, 'sellable_quantity' => 1]],
                'reason' => 'Cross-tenant outcome',
            ],
        ));
        $this->assertReceiptError('order_not_in_business', fn () => app(OrderReturnReceiptService::class)->receive(
            $s['business'],
            $other['order'],
            $s['user'],
            $outcome->id,
            [
                'lines' => [['order_item_id' => $otherA->id, 'received_quantity' => 1, 'sellable_quantity' => 1]],
                'reason' => 'Cross-tenant order',
            ],
        ));

        $this->assertSame(0, OrderReturnReceipt::query()->count());
        $this->assertSame($stockBefore, $this->stockOf($s['variants'][0]));
        $this->assertSame(0, (int) $a->fresh()->returned_quantity);
    }

    public function test_agent_cannot_record_a_return_receipt(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $outcome = $this->failDelivery($s, [2, 0]);
        $agent = User::factory()->create();
        app(BusinessService::class)->addMembership($s['business'], $agent, 'agent');

        $this->actingAs($agent)
            ->withSession([BusinessContext::SESSION_KEY => $s['business']->id])
            ->post(route('orders.return-receipts.store', [$s['order'], $outcome->id]), $this->receiptForm($a, 1, 1))
            ->assertForbidden();

        $this->assertSame(0, OrderReturnReceipt::query()->count());
        $this->asMember($s)
            ->get(route('orders.show', $s['order']))
            ->assertOk()
            ->assertSee('Record return receipt');
        $this->actingAs($agent)
            ->withSession([BusinessContext::SESSION_KEY => $s['business']->id])
            ->get(route('orders.show', $s['order']))
            ->assertOk()
            ->assertDontSee('Record return receipt');
    }

    /**
     * @param  list<int>  $failed
     */
    private function failDelivery(array $s, array $failed): OrderDeliveryOutcome
    {
        $lines = [];
        foreach ($this->items($s) as $index => $item) {
            if (($failed[$index] ?? 0) > 0) {
                $lines[] = ['order_item_id' => $item->id, 'quantity' => $failed[$index]];
            }
        }

        return app(OrderDeliveryService::class)->recordOutcome($s['business'], $s['order'], [
            'outcome' => 'failed',
            'source' => DeliverySource::Staff,
            'actor' => $s['user'],
            'lines' => $lines,
            'occurred_at' => now(),
            'reason' => 'Customer unreachable',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptForm(OrderItem $item, int $received, int $sellable): array
    {
        return [
            'lines' => [[
                'order_item_id' => $item->id,
                'received_quantity' => (string) $received,
                'sellable_quantity' => (string) $sellable,
            ]],
            'reason' => 'Goods received back',
            'occurred_at' => now('Asia/Colombo')->format('Y-m-d\TH:i'),
            'idempotency_key' => (string) str()->uuid(),
        ];
    }

    /**
     * @return array{user: User, business: Business, order: Order, variants: list<ProductVariant>}
     */
    private function scenario(string $suffix = ''): array
    {
        $slug = 'ret-'.($suffix !== '' ? $suffix : 'main').'-'.uniqid();
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => 'Returns '.$suffix, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'RET-P-'.$slug,
            'name' => 'Return Product',
            'is_active' => true,
        ]);

        $variants = [];
        foreach (['A' => '1500.00', 'B' => '500.00'] as $code => $price) {
            $variant = ProductVariant::query()->create([
                'product_id' => $product->id,
                'sku' => 'RET-V'.$code.'-'.$slug,
                'name' => 'Variant '.$code,
                'price' => $price,
                'is_available' => true,
            ]);
            app(StockMovementService::class)->openingBalance($business, $variant, [
                'quantity' => 10,
                'idempotency_key' => 'ret-open-'.$code.'-'.$slug,
            ]);
            $variants[] = $variant;
        }

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variants[0]->id, 'quantity' => 2],
                ['product_variant_id' => $variants[1]->id, 'quantity' => 1],
            ],
            'customer_name' => 'Buyer',
            'delivery_fee_amount' => '350.00',
            'user' => $user,
            'idempotency_key' => 'ret-order-'.$slug,
        ]);
        $order = app(OrderService::class)->confirm($business, $order, $user);

        $items = $order->items()->orderBy('id')->get()->values();
        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [
                ['order_item_id' => $items[0]->id, 'quantity' => 2],
                ['order_item_id' => $items[1]->id, 'quantity' => 1],
            ],
        ]);

        return [
            'user' => $user,
            'business' => $business,
            'order' => $order->fresh(),
            'variants' => $variants,
        ];
    }

    /**
     * @return list<OrderItem>
     */
    private function items(array $s): array
    {
        return $s['order']->items()->orderBy('id')->get()->values()->all();
    }

    private function stockOf(ProductVariant $variant): int
    {
        return (int) $variant->fresh()->stock_quantity;
    }

    private function asMember(array $s): static
    {
        return $this->actingAs($s['user'])->withSession([BusinessContext::SESSION_KEY => $s['business']->id]);
    }

    private function assertReceiptError(string $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected DeliveryOutcomeException [{$code}].");
        } catch (DeliveryOutcomeException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
        }
    }
}
