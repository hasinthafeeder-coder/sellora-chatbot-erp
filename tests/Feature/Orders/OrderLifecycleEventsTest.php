<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Exceptions\OrderInsufficientStockException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderLifecycleEvent;
use App\Domain\Orders\Services\OrderLifecycleEventService;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\StaffInbox\Enums\StaffInboxItemType;
use App\Domain\StaffInbox\Services\StaffInboxService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Task 32 Phase F — lifecycle events, outbound disabled by default (Decision 12).
 */
class OrderLifecycleEventsTest extends TestCase
{
    use RefreshDatabase;

    public function test_outbound_kill_switch_defaults_to_false(): void
    {
        $this->assertFalse((bool) config('sellora.notifications.order_lifecycle_outbound_enabled'));
    }

    public function test_confirm_fulfil_and_pay_record_disabled_events_without_outbound_sends(): void
    {
        Mail::fake();
        Http::fake();
        Queue::fake();

        [$user, $business, $variant] = $this->memberWithVariant('Event Shop', 'event-shop');
        $this->seedStock($business, $variant, 10, 'event-open');

        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 2]],
            'user' => $user,
            'idempotency_key' => 'event-order',
        ]);
        $order = app(OrderService::class)->confirm($business, $draft, $user)->load('items');

        // Idempotent confirm replay does not add a second event.
        app(OrderService::class)->confirm($business, $order, $user);

        $item = $order->items->first();
        $fulfilArgs = [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
            'idempotency_key' => 'event-batch',
        ];
        $batch = app(FulfilmentService::class)->fulfil($business, $order, $user, $fulfilArgs);
        app(FulfilmentService::class)->fulfil($business, $order, $user, $fulfilArgs); // replay

        $payment = app(OrderPaymentService::class)->recordCodCollection($business, $order, $user, [
            'amount' => '200.00',
            'reference' => 'COD-EVT-1',
            'idempotency_key' => 'event-cod',
        ]);

        $events = OrderLifecycleEvent::query()->where('business_id', $business->id)->orderBy('id')->get();

        $this->assertSame(
            [
                OrderLifecycleEventType::Confirmed->value,
                OrderLifecycleEventType::FulfilmentBatchCreated->value,
                OrderLifecycleEventType::PaymentStatusChanged->value,
            ],
            $events->pluck('event_type')->all(),
        );

        foreach ($events as $event) {
            $this->assertSame('disabled', $event->outbound_delivery_status);
            $this->assertSame($order->id, $event->order_id);
            $this->assertSame($user->id, $event->created_by_user_id);
        }

        $this->assertSame($batch->id, $events[1]->payload['fulfilment_batch_id']);
        $this->assertSame($payment->id, $events[2]->payload['payment_id']);
        $this->assertSame('paid', $events[2]->payload['order_payment_status']);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_bank_transfer_decisions_record_payment_events(): void
    {
        Mail::fake();
        Http::fake();

        [$user, $business, $variant] = $this->memberWithVariant('Bank Event Shop', 'bank-event-shop');
        $this->seedStock($business, $variant, 10, 'bank-event-open');
        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'payment_method' => 'Bank transfer',
            'user' => $user,
            'idempotency_key' => 'bank-event-order',
        ]);
        $order = app(OrderService::class)->confirm($business, $draft, $user);
        $service = app(OrderPaymentService::class);

        $first = $service->submitBankTransferEvidence($business, $order, $user, [
            'evidence_path' => $business->id.'/'.$order->id.'/a.png',
            'reference' => 'BANK-EVT-1',
        ]);
        $service->decideBankTransfer($business, $first, $user, 'rejected', 'Blurry');
        $service->decideBankTransfer($business, $first->fresh(), $user, 'rejected'); // replay

        $second = $service->submitBankTransferEvidence($business, $order->fresh(), $user, [
            'evidence_path' => $business->id.'/'.$order->id.'/b.png',
            'reference' => 'BANK-EVT-2',
        ]);
        $service->decideBankTransfer($business, $second, $user, 'paid');

        $events = OrderLifecycleEvent::query()
            ->where('event_type', OrderLifecycleEventType::PaymentStatusChanged->value)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $events);
        $this->assertSame('rejected', $events[0]->payload['payment_record_status']);
        $this->assertSame('paid', $events[1]->payload['payment_record_status']);
        $this->assertArrayNotHasKey('evidence_path', $events[0]->payload);
        $this->assertSame(['disabled', 'disabled'], $events->pluck('outbound_delivery_status')->all());

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_insufficient_stock_block_records_event_linked_to_inbox_item(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Short Shop', 'short-shop');
        $this->seedStock($business, $variant, 1, 'short-open');
        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 5]],
            'user' => $user,
            'idempotency_key' => 'short-order',
        ]);

        try {
            app(OrderService::class)->confirm($business, $draft, $user);
            $this->fail('Expected insufficient stock.');
        } catch (OrderInsufficientStockException) {
            // expected
        }

        $event = OrderLifecycleEvent::query()
            ->where('event_type', OrderLifecycleEventType::InsufficientStockBlocked->value)
            ->firstOrFail();

        $this->assertSame($business->id, $event->business_id);
        $this->assertSame($draft->id, $event->order_id);
        $this->assertNotNull($event->staff_inbox_item_id);
        $this->assertSame('disabled', $event->outbound_delivery_status);
        $this->assertSame(0, OrderLifecycleEvent::query()
            ->where('event_type', OrderLifecycleEventType::Confirmed->value)->count());
    }

    public function test_event_failure_never_rolls_back_the_confirmation(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Resilient Shop', 'resilient-shop');
        $this->seedStock($business, $variant, 5, 'resilient-open');
        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'user' => $user,
            'idempotency_key' => 'resilient-order',
        ]);

        // Force the insert to fail: drop the events table.
        // OrderLifecycleEventService wraps persistence in a savepoint so a
        // PostgreSQL insert failure cannot abort the outer RefreshDatabase
        // transaction (SQLSTATE 25P02) and poison $confirmed->fresh().
        Schema::drop('order_lifecycle_events');

        $confirmed = app(OrderService::class)->confirm($business, $draft, $user);

        $this->assertSame('confirmed', $confirmed->fresh()->status->value);
        $this->assertNull(app(OrderLifecycleEventService::class)->record($business, 'order.confirmed', $confirmed));
    }

    public function test_enabled_flag_marks_pending_but_still_sends_nothing(): void
    {
        Mail::fake();
        Http::fake();
        config(['sellora.notifications.order_lifecycle_outbound_enabled' => true]);

        [, $business] = $this->memberWithBusiness('Flag Shop', 'flag-shop');
        $event = app(OrderLifecycleEventService::class)->record($business, 'order.confirmed');

        $this->assertSame('pending', $event->outbound_delivery_status);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_event_service_rejects_cross_tenant_order(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Tenant A', 'evt-tenant-a');
        [, $businessB] = $this->memberWithBusiness('Tenant B', 'evt-tenant-b');
        $order = app(OrderService::class)->createDraft($businessA, [
            'items' => [['product_variant_id' => $variantA->id, 'quantity' => 1]],
            'user' => $userA,
        ]);

        $this->assertNull(app(OrderLifecycleEventService::class)->record($businessB, 'order.confirmed', $order));
        $this->assertSame(0, OrderLifecycleEvent::query()->count());
    }

    public function test_inbox_index_lists_only_open_items_for_the_active_business(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Inbox A', 'inbox-a');
        [, $businessB, $variantB] = $this->memberWithVariant('Inbox B', 'inbox-b');

        $orderA = $this->draft($businessA, $userA, $variantA, 'inbox-a-order');
        $orderB = $this->draft($businessB, User::factory()->create(), $variantB, 'inbox-b-order');

        $inbox = app(StaffInboxService::class);
        $inbox->recordInsufficientStockForConfirm($businessA, $orderA, [
            ['product_variant_id' => $variantA->id, 'sku' => 'VAR-inbox-a', 'ordered' => 5, 'available' => 1],
        ]);
        $inbox->recordInsufficientStockForConfirm($businessB, $orderB, [
            ['product_variant_id' => $variantB->id, 'sku' => 'VAR-inbox-b', 'ordered' => 9, 'available' => 0],
        ]);
        $resolved = $inbox->openOrReuse(
            $businessA,
            StaffInboxItemType::CustomerChangeRequest,
            'order',
            (int) $orderA->id,
            'resolved_one',
            'Resolved item should be hidden.',
        );
        $resolved->forceFill(['status' => 'resolved'])->save();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get('/inbox')
            ->assertOk()
            ->assertSee('Order #'.$orderA->id.' cannot be confirmed')
            ->assertSee(route('orders.show', $orderA))
            ->assertDontSee('Order #'.$orderB->id.' cannot be confirmed')
            ->assertDontSee('Resolved item should be hidden.')
            ->assertDontSee('Send')
            ->assertDontSee('action="'.url('/inbox').'"', false);

        // Read-only: no write routes exist under /inbox.
        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->post('/inbox')
            ->assertStatus(405);
    }

    public function test_inbox_requires_authentication_and_membership(): void
    {
        $this->get('/inbox')->assertRedirect();

        [, $business] = $this->memberWithBusiness('Member Biz', 'inbox-member');
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get('/inbox')
            ->assertForbidden();
    }

    private function draft(Business $business, User $user, ProductVariant $variant, string $key): Order
    {
        return app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'user' => $user,
            'idempotency_key' => $key,
        ]);
    }

    private function seedStock(Business $business, ProductVariant $variant, int $quantity, string $key): void
    {
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => $quantity,
            'idempotency_key' => $key,
        ]);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(string $name, string $slug): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROD-'.$slug,
            'name' => 'Test Product',
            'description' => null,
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'VAR-'.$slug,
            'name' => 'Default',
            'price' => '100.00',
            'cost_price' => '1.00',
            'is_available' => true,
        ]);

        return [$user, $business, $variant];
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
}
