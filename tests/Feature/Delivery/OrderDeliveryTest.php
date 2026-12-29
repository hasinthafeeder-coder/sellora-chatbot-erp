<?php

namespace Tests\Feature\Delivery;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Attribution\Services\DeliveredOrderConversionRecorder;
use App\Domain\Attribution\Services\MetaMarketingConnectionService;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Services\DeliveryCorrectionResult;
use App\Domain\Delivery\Services\OrderDeliveryService;
use App\Domain\Delivery\Services\OrderQuantityResolutionService;
use App\Domain\Fulfilment\Enums\OrderFulfilmentState;
use App\Domain\Fulfilment\Exceptions\FulfilmentException;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderLifecycleEvent;
use App\Domain\Orders\Models\OrderQuantityResolution;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Exceptions\PaymentException;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stage 4 — authoritative delivery outcomes (staff path + shared service) and
 * the order-level Meta Purchase condition. Meta is always faked.
 */
class OrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const DATASET = '2220002220002';

    private const EVENTS_URL = 'graph.facebook.com/v21.0/'.self::DATASET.'/events';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.graph_version' => 'v21.0',
            'meta.capi.enabled' => true,
            'meta.capi.lease_seconds' => 300,
            'meta.capi.max_event_age_hours' => 168,
            'meta.capi.test_event_code' => null,
        ]);
    }

    // ---------------------------------------------------------------------
    // Staff path
    // ---------------------------------------------------------------------

    public function test_staff_records_full_delivery_without_changing_stock_order_status_or_payment(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        $movementsBefore = StockMovement::query()->count();

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [2, 1]))
            ->assertRedirect(route('orders.show', $s['order']))
            ->assertSessionHas('success');

        $order = $s['order']->fresh('items');
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame([2, 1], $order->items->sortBy('id')->pluck('delivered_quantity')->values()->all());
        $this->assertSame([0, 0], $order->items->sortBy('id')->pluck('failed_delivery_quantity')->values()->all());
        $this->assertTrue($order->isDeliveryComplete());
        $this->assertSame($movementsBefore, StockMovement::query()->count(), 'Delivery never moves stock.');
        $this->assertSame(OrderPaymentState::Unpaid, $order->paymentState());

        $outcome = OrderDeliveryOutcome::query()->sole();
        $this->assertSame(DeliveryOutcome::Delivered, $outcome->outcome);
        $this->assertSame(DeliverySource::Staff, $outcome->source);
        $this->assertSame($s['user']->id, $outcome->recorded_by_user_id);
        $this->assertCount(2, $outcome->lines);

        $this->assertSame(1, OrderLifecycleEvent::query()->where('order_id', $order->id)
            ->where('event_type', OrderLifecycleEventType::DeliveryRecorded->value)->count());
        $this->assertTrue(SecurityAuditEvent::query()->where('event_type', 'order.delivery_recorded')->exists());

        $event = MetaConversionEvent::query()->sole();
        $this->assertSame(MetaConversionEventStatus::Sent, $event->status);
        $this->assertSame('3500.00', (string) $event->value, '2 × 1500 + 1 × 500; delivery fee excluded.');
    }

    public function test_order_page_shows_delivery_panel_for_members(): void
    {
        $s = $this->scenario();

        $this->asMember($s)
            ->get(route('orders.show', $s['order']))
            ->assertOk()
            ->assertSee('Record delivery outcome')
            ->assertSee('Delivery does not change stock, order status, or payment.');
    }

    public function test_staff_cannot_deliver_more_than_issued_quantity(): void
    {
        $s = $this->scenario(fulfil: [1, 0]);

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [2, 0]))
            ->assertSessionHasErrors('delivery');

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [0, 1]))
            ->assertSessionHasErrors('delivery');

        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
        $this->assertSame([0, 0], $s['order']->items()->orderBy('id')->pluck('delivered_quantity')->all());
    }

    public function test_failed_delivery_requires_reason_and_never_restocks(): void
    {
        $s = $this->scenario();
        Http::fake();
        $stockBefore = $this->stockOf($s['variants'][0]);

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [2, 1], ['outcome' => 'failed']))
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [2, 1], ['outcome' => 'failed', 'reason' => 'Customer unreachable']))
            ->assertSessionHas('success');

        $order = $s['order']->fresh('items');
        $this->assertSame([2, 1], $order->items->sortBy('id')->pluck('failed_delivery_quantity')->values()->all());
        $this->assertSame($stockBefore, $this->stockOf($s['variants'][0]), 'Failed delivery never restocks (LD-13).');
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertFalse($order->isDeliveryComplete(), 'Nothing delivered: not delivery-complete.');
        $this->assertSame(0, MetaConversionEvent::query()->count(), 'No Purchase when nothing was delivered.');
        Http::assertNothingSent();
    }

    public function test_double_submit_with_same_key_records_once(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        $form = $this->form($s, [1, 0]);

        $this->asMember($s)->post(route('orders.deliveries.store', $s['order']), $form)->assertSessionHas('success');
        $this->asMember($s)->post(route('orders.deliveries.store', $s['order']), $form)->assertSessionHas('success');

        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
        $this->assertSame(1, (int) $s['order']->items()->orderBy('id')->first()->delivered_quantity);
    }

    public function test_reused_key_with_different_payload_is_rejected(): void
    {
        $s = $this->scenario();
        $form = $this->form($s, [1, 0]);

        $this->asMember($s)->post(route('orders.deliveries.store', $s['order']), $form)->assertSessionHas('success');
        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [2, 0], ['idempotency_key' => $form['idempotency_key']]))
            ->assertSessionHasErrors('delivery');

        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
    }

    public function test_backdate_limit_and_future_rule_are_enforced_server_side(): void
    {
        $s = $this->scenario();
        $tz = 'Asia/Colombo';

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0], [
                'occurred_at' => now($tz)->subDays(8)->format('Y-m-d\TH:i'),
            ]))
            ->assertSessionHasErrors('delivery');

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0], [
                'occurred_at' => now($tz)->addHour()->format('Y-m-d\TH:i'),
            ]))
            ->assertSessionHasErrors('delivery');

        $this->assertSame(0, OrderDeliveryOutcome::query()->count());

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0], [
                'occurred_at' => now($tz)->subDays(6)->format('Y-m-d\TH:i'),
            ]))
            ->assertSessionHas('success');

        $outcome = OrderDeliveryOutcome::query()->sole();
        $this->assertTrue($outcome->occurred_at->between(now()->subDays(6)->subMinutes(2), now()->subDays(6)->addMinutes(2)), 'Business-local input stored as the same instant.');
    }

    public function test_other_tenant_cannot_record_delivery_and_client_ids_are_prohibited(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');

        $this->asMember($other)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0]))
            ->assertForbidden();

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0], ['business_id' => $other['business']->id]))
            ->assertForbidden();

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0], ['business_id' => $s['business']->id, 'source' => 'feeder']))
            ->assertSessionHasErrors(['business_id', 'source']);

        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    public function test_draft_order_cannot_record_delivery(): void
    {
        $s = $this->scenario();
        $draft = app(OrderService::class)->createDraft($s['business'], [
            'items' => [['product_variant_id' => $s['variants'][0]->id, 'quantity' => 1]],
            'user' => $s['user'],
            'idempotency_key' => 'draft-delivery',
        ]);

        try {
            $this->service()->recordOutcome($s['business'], $draft, $this->input($s, [['order_item_id' => $draft->items()->first()->id, 'quantity' => 1]]));
            $this->fail('Draft order accepted a delivery outcome.');
        } catch (DeliveryOutcomeException $e) {
            $this->assertSame('order_not_confirmed', $e->errorCode);
        }
    }

    // ---------------------------------------------------------------------
    // Order-level Purchase condition and value
    // ---------------------------------------------------------------------

    public function test_partial_delivery_sends_purchase_only_after_every_line_is_terminal(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        [$a, $b] = $this->items($s);

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 1]]));
        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $b->id, 'quantity' => 1]]));
        $this->assertSame(0, MetaConversionEvent::query()->count(), 'Line A still has an issued unit without an outcome.');

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 1]], 'failed', 'Damaged in transit'));

        $event = MetaConversionEvent::query()->sole();
        $this->assertSame('2000.00', (string) $event->value, '1 × 1500 + 1 × 500 delivered; failed unit excluded.');
        $this->assertSame(MetaConversionEventStatus::Sent, $event->status);
        Http::assertSentCount(1);
    }

    public function test_unfulfilled_quantity_blocks_purchase(): void
    {
        $s = $this->scenario(fulfil: [2, 0]);
        Http::fake();
        [$a] = $this->items($s);

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]]));

        $this->assertFalse($s['order']->fresh('items')->isDeliveryComplete());
        $this->assertSame(0, MetaConversionEvent::query()->count(), 'No terminal outcome is inferred for unfulfilled quantity.');
    }

    public function test_purchase_event_time_is_latest_delivered_time(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        [$a, $b] = $this->items($s);
        $first = CarbonImmutable::now()->subDays(2)->startOfMinute();
        $second = CarbonImmutable::now()->subDay()->startOfMinute();

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $b->id, 'quantity' => 1]], occurredAt: $second));
        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]], occurredAt: $first));

        $this->assertSame($second->getTimestamp(), MetaConversionEvent::query()->sole()->event_time->getTimestamp());
    }

    public function test_meta_failure_never_blocks_delivery_recording(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['error' => ['message' => 'down', 'code' => 2]], 503)]);

        $this->asMember($s)
            ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [2, 1]))
            ->assertSessionHas('success');

        $this->assertTrue($s['order']->fresh('items')->isDeliveryComplete());
        $this->assertSame(MetaConversionEventStatus::RetryScheduled, MetaConversionEvent::query()->sole()->status);
    }

    public function test_conversion_recorder_database_error_never_rolls_back_the_delivery(): void
    {
        $s = $this->scenario();
        Http::fake();
        $this->app->instance(ModuleEntitlementService::class, new class(app(SecurityAuditLogger::class)) extends ModuleEntitlementService
        {
            public function isEnabled(Business|int|null $business, BusinessModule $module): bool
            {
                if ($module === BusinessModule::MetaAdsManager) {
                    DB::select('select * from stage4_table_that_does_not_exist');
                }

                return parent::isEnabled($business, $module);
            }
        });
        $this->app->forgetInstance(DeliveredOrderConversionRecorder::class);
        $this->app->forgetInstance(OrderDeliveryService::class);

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));

        $this->assertTrue($s['order']->fresh('items')->isDeliveryComplete());
        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
        $this->assertSame(0, MetaConversionEvent::query()->count());
    }

    public function test_all_failed_order_is_terminal_but_records_no_purchase(): void
    {
        $s = $this->scenario();
        Http::fake();

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null, 'failed', 'Customer unreachable'));

        $order = $s['order']->fresh('items');
        $this->assertSame(0, $order->totalAwaitingDeliveryOutcomeQuantity());
        $this->assertFalse($order->isDeliveryComplete(), 'Delivery-complete requires at least one delivered unit.');
        $this->assertSame(0, MetaConversionEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_redelivery_of_failed_goods_is_rejected_and_never_double_counts_the_purchase(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        [$a, $b] = $this->items($s);

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]]));
        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $b->id, 'quantity' => 1]], 'failed', 'Address not found'));
        $this->assertSame('3000.00', (string) MetaConversionEvent::query()->sole()->value);

        foreach ([[$b->id, 'delivered'], [$a->id, 'delivered'], [$a->id, 'failed']] as [$itemId, $outcome]) {
            try {
                $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $itemId, 'quantity' => 1]], $outcome, 'Correction attempt'));
                $this->fail('An outcome for already-terminal quantity was accepted.');
            } catch (DeliveryOutcomeException $e) {
                $this->assertSame('quantity_exceeds_eligible', $e->errorCode);
            }
        }

        $this->assertSame(2, OrderDeliveryOutcome::query()->count());
        $event = MetaConversionEvent::query()->sole();
        $this->assertSame('3000.00', (string) $event->value);
        $this->assertSame(MetaConversionEventStatus::Sent, $event->status);
        Http::assertSentCount(1);
    }

    public function test_kill_switch_holds_the_purchase_instead_of_sending(): void
    {
        $s = $this->scenario();
        config(['meta.capi.enabled' => false]);
        Http::fake();

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));

        $event = MetaConversionEvent::query()->sole();
        $this->assertSame(MetaConversionEventStatus::Blocked, $event->status);
        Http::assertNothingSent();
    }

    public function test_no_purchase_without_observed_ctwa_clid(): void
    {
        $s = $this->scenario(withClid: false);
        Http::fake();

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));

        $event = MetaConversionEvent::query()->sole();
        $this->assertSame(MetaConversionEventStatus::Skipped, $event->status);
        Http::assertNothingSent();
    }

    public function test_cod_gate_is_unchanged_by_delivery(): void
    {
        $s = $this->scenario(fulfil: [0, 0]);

        $this->expectException(PaymentException::class);
        app(OrderPaymentService::class)->recordCodCollection($s['business'], $s['order'], $s['user'], [
            'amount' => '100.00',
            'idempotency_key' => 'cod-before-fulfil',
        ]);
    }

    // ---------------------------------------------------------------------
    // Stage 4.2 Decision 1 — resolution of never-issued quantity
    // ---------------------------------------------------------------------

    public function test_resolving_unissued_quantity_completes_delivery_without_touching_money_stock_or_status(): void
    {
        $s = $this->scenario(fulfil: [1, 1]);
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        [$a, $b] = $this->items($s);
        $totalBefore = (string) $s['order']->total;
        $dueBefore = app(OrderPaymentService::class)->outstandingAmount($s['order']);
        $stockBefore = [$this->stockOf($s['variants'][0]), $this->stockOf($s['variants'][1])];
        $movementsBefore = StockMovement::query()->count();

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));
        $this->assertFalse($s['order']->fresh('items')->isDeliveryComplete(), 'One unit of line A was never issued.');
        $this->assertSame(0, MetaConversionEvent::query()->count());

        $this->asMember($s)
            ->post(route('orders.quantity-resolutions.store', $s['order']), [
                'lines' => [['order_item_id' => $a->id, 'quantity' => '1'], ['order_item_id' => $b->id, 'quantity' => '0']],
                'reason' => 'Supplier discontinued the item',
                'idempotency_key' => (string) str()->uuid(),
            ])
            ->assertRedirect(route('orders.show', $s['order']))
            ->assertSessionHas('success');

        $order = $s['order']->fresh('items');
        $this->assertTrue($order->isDeliveryComplete());
        $this->assertSame([1, 0], $order->items->sortBy('id')->pluck('resolved_unfulfilled_quantity')->values()->all());
        $this->assertSame([1, 1], $order->items->sortBy('id')->pluck('delivered_quantity')->values()->all(), 'Resolved units are not delivered.');
        $this->assertSame([1, 1], $order->items->sortBy('id')->pluck('fulfilled_quantity')->values()->all());
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame($totalBefore, (string) $order->total);
        $this->assertSame($dueBefore, app(OrderPaymentService::class)->outstandingAmount($order));
        $this->assertSame($stockBefore, [$this->stockOf($s['variants'][0]), $this->stockOf($s['variants'][1])]);
        $this->assertSame($movementsBefore, StockMovement::query()->count());
        $this->assertNotSame(OrderFulfilmentState::Completed, $order->fulfilmentState(), 'Fulfilment and completed-sales reporting are unchanged.');
        $this->assertFalse(Order::query()->completedSales()->whereKey($order->id)->exists());

        $resolution = OrderQuantityResolution::query()->sole();
        $this->assertSame($s['user']->id, $resolution->resolved_by_user_id);
        $this->assertSame('Supplier discontinued the item', $resolution->reason);
        $this->assertNotNull($resolution->occurred_at);
        $this->assertSame([[$a->id, 1]], $resolution->lines->map(fn ($line) => [(int) $line->order_item_id, (int) $line->quantity])->all());
        $this->assertSame(1, OrderLifecycleEvent::query()->where('order_id', $order->id)->where('event_type', OrderLifecycleEventType::QuantityResolved->value)->count());
        $this->assertTrue(SecurityAuditEvent::query()->where('event_type', 'order.quantity_resolved')->exists());

        $event = MetaConversionEvent::query()->sole();
        $this->assertSame('2000.00', (string) $event->value, 'Only delivered units count: 1 × 1500 + 1 × 500.');
    }

    public function test_resolution_is_idempotent_and_cannot_over_resolve_or_be_fulfilled_later(): void
    {
        $s = $this->scenario(fulfil: [0, 1]);
        [$a] = $this->items($s);
        $resolutions = app(OrderQuantityResolutionService::class);
        $input = ['lines' => [['order_item_id' => $a->id, 'quantity' => 2]], 'reason' => 'Out of production', 'idempotency_key' => 'res-1'];

        $first = $resolutions->resolve($s['business'], $s['order'], $s['user'], $input);
        $replay = $resolutions->resolve($s['business'], $s['order'], $s['user'], $input);
        $this->assertSame($first->id, $replay->id);

        $this->assertDeliveryError('idempotency_conflict', fn () => $resolutions->resolve($s['business'], $s['order'], $s['user'], ['lines' => [['order_item_id' => $a->id, 'quantity' => 1]]] + $input));
        $this->assertDeliveryError('quantity_exceeds_unissued', fn () => $resolutions->resolve($s['business'], $s['order'], $s['user'], ['lines' => [['order_item_id' => $a->id, 'quantity' => 1]], 'reason' => 'Again']));
        $this->assertDeliveryError('reason_required', fn () => $resolutions->resolve($s['business'], $s['order'], $s['user'], ['lines' => [['order_item_id' => $a->id, 'quantity' => 1]]]));

        $this->assertSame(2, (int) $a->fresh()->resolved_unfulfilled_quantity);
        $this->assertSame(0, $a->fresh()->fulfillableQuantity());

        $this->expectException(FulfilmentException::class);
        app(FulfilmentService::class)->fulfil($s['business'], $s['order'], $s['user'], ['lines' => [['order_item_id' => $a->id, 'quantity' => 1]]]);
    }

    public function test_resolving_everything_with_nothing_delivered_records_no_purchase(): void
    {
        $s = $this->scenario(fulfil: [0, 0]);
        Http::fake();
        [$a, $b] = $this->items($s);

        app(OrderQuantityResolutionService::class)->resolve($s['business'], $s['order'], $s['user'], [
            'lines' => [['order_item_id' => $a->id, 'quantity' => 2], ['order_item_id' => $b->id, 'quantity' => 1]],
            'reason' => 'Customer will not receive these goods',
        ]);

        $order = $s['order']->fresh('items');
        $this->assertSame(0, $order->totalAwaitingDeliveryOutcomeQuantity());
        $this->assertFalse($order->isDeliveryComplete(), 'Nothing delivered: not delivery-complete.');
        $this->assertSame(0, MetaConversionEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_resolution_rejects_financial_adjustments_and_cancellation(): void
    {
        $s = $this->scenario(fulfil: [1, 1]);
        [$a] = $this->items($s);

        foreach (['amount' => '100.00', 'adjustment_amount' => '-1500.00', 'refund' => '1', 'cancel_order' => '1', 'restock' => '1', 'status' => 'cancelled'] as $field => $value) {
            $this->asMember($s)
                ->post(route('orders.quantity-resolutions.store', $s['order']), [
                    'lines' => [['order_item_id' => $a->id, 'quantity' => '1']],
                    'reason' => 'Try to adjust',
                    $field => $value,
                ])
                ->assertSessionHasErrors($field);
        }

        $this->assertDeliveryError('financial_adjustment_not_supported', fn () => app(OrderQuantityResolutionService::class)
            ->resolve($s['business'], $s['order'], $s['user'], ['lines' => [['order_item_id' => $a->id, 'quantity' => 1]], 'reason' => 'x', 'amount' => '1.00']));

        $this->assertSame(0, OrderQuantityResolution::query()->count());
        $this->assertSame(0, (int) $a->fresh()->resolved_unfulfilled_quantity);
        $this->assertSame(OrderStatus::Confirmed, $s['order']->fresh()->status);
    }

    public function test_resolution_and_corrections_are_tenant_isolated(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');
        [$a] = $this->items($s);
        $outcome = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 1]]));

        $this->asMember($other)
            ->post(route('orders.quantity-resolutions.store', $s['order']), ['lines' => [['order_item_id' => $a->id, 'quantity' => '1']], 'reason' => 'x'])
            ->assertForbidden();
        $this->asMember($other)
            ->post(route('orders.deliveries.void', [$s['order'], $outcome->id]), ['reason' => 'x'])
            ->assertForbidden();
        $this->asMember($other)
            ->post(route('orders.deliveries.redeliver', [$s['order'], $outcome->id]), ['lines' => [['order_item_id' => $a->id, 'quantity' => '1']], 'reason' => 'x'])
            ->assertForbidden();

        [$otherA] = $this->items($other);
        $otherOutcome = $this->service()->recordOutcome($other['business'], $other['order'], $this->input($other, [['order_item_id' => $otherA->id, 'quantity' => 1]]));
        $this->assertDeliveryError('outcome_not_found', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $otherOutcome->id, ['reason' => 'Cross-tenant']));

        $this->assertSame(0, OrderDeliveryOutcome::query()->where('outcome', 'voided')->count());
    }

    // ---------------------------------------------------------------------
    // Stage 4.2 Decision 2 — append-only corrections and re-delivery
    // ---------------------------------------------------------------------

    public function test_void_reverses_counters_keeps_the_original_and_is_audited(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $movementsBefore = StockMovement::query()->count();
        $original = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]]));

        $this->asMember($s)
            ->post(route('orders.deliveries.void', [$s['order'], $original->id]), ['reason' => 'Recorded on the wrong order', 'idempotency_key' => 'void-1'])
            ->assertRedirect(route('orders.show', $s['order']))
            ->assertSessionHas('success');

        $this->assertSame(0, (int) $a->fresh()->delivered_quantity);
        $this->assertSame(2, OrderDeliveryOutcome::query()->count());
        $this->assertSame(DeliveryOutcome::Delivered, $original->fresh()->outcome, 'The original record is never changed.');

        $void = OrderDeliveryOutcome::query()->where('outcome', 'voided')->sole();
        $this->assertSame((int) $original->id, (int) $void->corrects_outcome_id);
        $this->assertSame('Recorded on the wrong order', $void->reason);
        $this->assertSame($s['user']->id, $void->recorded_by_user_id);
        $this->assertSame(DeliverySource::Staff, $void->source);
        $this->assertSame([[$a->id, 2]], $void->lines->map(fn ($line) => [(int) $line->order_item_id, (int) $line->quantity])->all());
        $this->assertSame($movementsBefore, StockMovement::query()->count(), 'Corrections never move stock.');
        $this->assertSame(1, OrderLifecycleEvent::query()->where('event_type', OrderLifecycleEventType::DeliveryCorrected->value)->count());
        $this->assertTrue(SecurityAuditEvent::query()->where('event_type', 'order.delivery_voided')->exists());

        $this->asMember($s)
            ->post(route('orders.deliveries.void', [$s['order'], $original->id]), ['reason' => 'Recorded on the wrong order', 'idempotency_key' => 'void-1'])
            ->assertSessionHas('success');
        $this->assertSame(1, OrderDeliveryOutcome::query()->where('outcome', 'voided')->count(), 'Duplicate submission replays.');

        $this->assertDeliveryError('already_voided', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $original->id, ['reason' => 'Again']));
        $this->assertDeliveryError('cannot_void_void', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $void->id, ['reason' => 'Undo']));
        $this->assertDeliveryError('reason_required', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $original->id, []));

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]]));
        $this->assertSame(2, (int) $a->fresh()->delivered_quantity, 'Voided quantity can be recorded again correctly.');
    }

    public function test_redelivery_moves_failed_units_to_delivered_only_when_records_reconcile(): void
    {
        $s = $this->scenario();
        config(['meta.capi.enabled' => false]);
        [$a, $b] = $this->items($s);
        $movementsBefore = StockMovement::query()->count();

        $failed = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]], 'failed', 'Customer not home'));
        $delivered = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $b->id, 'quantity' => 1]]));

        $this->assertDeliveryError('not_a_failed_outcome', fn () => $this->redeliver($s, $delivered->id, $b->id, 1));
        $this->assertDeliveryError('line_not_in_outcome', fn () => $this->redeliver($s, $failed->id, $b->id, 1));
        $this->assertDeliveryError('quantity_exceeds_failed', fn () => $this->redeliver($s, $failed->id, $a->id, 3));
        $this->assertDeliveryError('occurred_before_failure', fn () => $this->redeliver($s, $failed->id, $a->id, 1, CarbonImmutable::now()->subDays(2)));
        $this->assertDeliveryError('reason_required', fn () => $this->service()->recordRedelivery($s['business'], $s['order'], $s['user'], (int) $failed->id, [
            'lines' => [['order_item_id' => $a->id, 'quantity' => 1]], 'occurred_at' => CarbonImmutable::now(),
        ]));

        $this->asMember($s)
            ->post(route('orders.deliveries.redeliver', [$s['order'], $failed->id]), [
                'lines' => [['order_item_id' => $a->id, 'quantity' => '1']],
                'occurred_at' => now('Asia/Colombo')->format('Y-m-d\TH:i'),
                'reason' => 'Second attempt succeeded',
                'idempotency_key' => 'redeliver-1',
            ])
            ->assertSessionHas('success');

        $a->refresh();
        $this->assertSame([1, 1], [(int) $a->delivered_quantity, (int) $a->failed_delivery_quantity]);
        $this->assertTrue(SecurityAuditEvent::query()->where('event_type', 'order.delivery_redelivered')->exists());

        $this->assertDeliveryError('void_redeliveries_first', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $failed->id, ['reason' => 'x']));

        $second = $this->redeliver($s, $failed->id, $a->id, 1);
        $this->assertDeliveryError('quantity_exceeds_failed', fn () => $this->redeliver($s, $failed->id, $a->id, 1));
        $this->assertSame([2, 0], [(int) $a->fresh()->delivered_quantity, (int) $a->fresh()->failed_delivery_quantity]);
        $this->assertTrue($s['order']->fresh('items')->isDeliveryComplete());

        $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $second->outcome->id, ['reason' => 'Courier confirmation was wrong']);
        $this->assertSame([1, 1], [(int) $a->fresh()->delivered_quantity, (int) $a->fresh()->failed_delivery_quantity]);
        $this->assertSame($movementsBefore, StockMovement::query()->count(), 'No automatic restock or return receipt.');
        $this->assertSame(OrderStatus::Confirmed, $s['order']->fresh()->status);
    }

    public function test_corrections_are_rejected_and_routed_to_review_when_records_do_not_reconcile(): void
    {
        $s = $this->scenario();
        [$a] = $this->items($s);
        $outcome = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]]));
        OrderItem::query()->whereKey($a->id)->update(['delivered_quantity' => 1]);

        $this->assertDeliveryError('ledger_mismatch', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $outcome->id, ['reason' => 'x']));

        $this->assertSame(0, OrderDeliveryOutcome::query()->where('outcome', 'voided')->count());
        $this->assertSame(1, StaffInboxItem::query()->where('reason', 'ledger_mismatch')->where('business_id', $s['business']->id)->count());
    }

    public function test_correction_idempotency_key_cannot_be_reused_for_a_different_correction(): void
    {
        $s = $this->scenario();
        [$a, $b] = $this->items($s);
        $first = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 1]]));
        $second = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $b->id, 'quantity' => 1]]));

        $result = $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $first->id, ['reason' => 'x', 'idempotency_key' => 'k-1']);
        $this->assertFalse($result->replayed);
        $this->assertTrue($this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $first->id, ['reason' => 'x', 'idempotency_key' => 'k-1'])->replayed);
        $this->assertDeliveryError('idempotency_conflict', fn () => $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $second->id, ['reason' => 'x', 'idempotency_key' => 'k-1']));
    }

    public function test_record_outcome_accepts_only_delivered_or_failed(): void
    {
        $s = $this->scenario();

        foreach (['voided', 'redelivered'] as $kind) {
            $this->assertDeliveryError('invalid_outcome', fn () => $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null, $kind, 'x')));
            $this->asMember($s)
                ->post(route('orders.deliveries.store', $s['order']), $this->form($s, [1, 0], ['outcome' => $kind, 'reason' => 'x']))
                ->assertSessionHasErrors('outcome');
        }

        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    // ---------------------------------------------------------------------
    // Stage 4.2 Decision 3 — Meta handling after corrections
    // ---------------------------------------------------------------------

    public function test_correction_cancels_an_unsent_purchase_and_never_records_a_second_one(): void
    {
        $s = $this->scenario();
        config(['meta.capi.enabled' => false]);
        Http::fake();
        [$a, $b] = $this->items($s);

        $delivered = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));
        $this->assertSame(MetaConversionEventStatus::Blocked, MetaConversionEvent::query()->sole()->status);

        $result = $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $delivered->id, ['reason' => 'Courier scanned the wrong parcel']);
        $this->assertSame(DeliveredOrderConversionRecorder::RECONCILE_CANCELLED, $result->conversion);

        $event = MetaConversionEvent::query()->sole();
        $this->assertSame(MetaConversionEventStatus::Cancelled, $event->status);
        $this->assertSame('delivery_corrected', $event->status_reason);

        config(['meta.capi.enabled' => true]);
        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));
        $this->assertTrue($s['order']->fresh('items')->isDeliveryComplete());
        $this->assertSame(1, MetaConversionEvent::query()->count(), 'One Purchase per order: a cancelled event is not replaced automatically.');
        $this->assertSame(MetaConversionEventStatus::Cancelled, MetaConversionEvent::query()->sole()->status);
        Http::assertNothingSent();
    }

    public function test_correction_after_purchase_was_sent_preserves_it_and_opens_review(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);

        $delivered = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));
        $sent = MetaConversionEvent::query()->sole();
        $this->assertSame(MetaConversionEventStatus::Sent, $sent->status);

        $result = $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $delivered->id, ['reason' => 'Goods came back']);

        $this->assertSame(DeliveredOrderConversionRecorder::RECONCILE_REVIEW, $result->conversion);
        $after = MetaConversionEvent::query()->sole();
        $this->assertSame(MetaConversionEventStatus::Sent, $after->status, 'Sent events are never retracted or overwritten.');
        $this->assertSame((string) $sent->value, (string) $after->value);
        $this->assertSame(1, StaffInboxItem::query()->where('reason', 'conversion_already_sent')->where('order_id', $s['order']->id)->count());
        Http::assertSentCount(1);
    }

    public function test_redelivery_after_a_sent_partial_purchase_never_resends_and_opens_review(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);
        [$a, $b] = $this->items($s);

        $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 2]]));
        $failed = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $b->id, 'quantity' => 1]], 'failed', 'Refused'));
        $this->assertSame('3000.00', (string) MetaConversionEvent::query()->sole()->value);

        $result = $this->redeliver($s, $failed->id, $b->id, 1);

        $this->assertSame(DeliveredOrderConversionRecorder::RECONCILE_REVIEW, $result->conversion);
        $this->assertSame('3000.00', (string) MetaConversionEvent::query()->sole()->value);
        Http::assertSentCount(1);
    }

    public function test_correction_while_a_send_may_be_in_flight_goes_to_review(): void
    {
        $s = $this->scenario();
        config(['meta.capi.enabled' => false]);
        $delivered = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));

        foreach ([MetaConversionEventStatus::Processing, MetaConversionEventStatus::ActionRequired] as $index => $status) {
            MetaConversionEvent::query()->update(['status' => $status->value]);
            $target = $index === 0 ? $delivered : $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, null));

            $result = $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $target->id, ['reason' => 'Check '.$status->value]);

            $this->assertSame(DeliveredOrderConversionRecorder::RECONCILE_REVIEW, $result->conversion);
            $this->assertSame($status, MetaConversionEvent::query()->sole()->status);
        }
    }

    public function test_delivery_corrections_are_visible_on_the_order_page(): void
    {
        $s = $this->scenario(fulfil: [1, 1]);
        [$a] = $this->items($s);
        $failed = $this->service()->recordOutcome($s['business'], $s['order'], $this->input($s, [['order_item_id' => $a->id, 'quantity' => 1]], 'failed', 'Customer not home'));

        $this->asMember($s)
            ->get(route('orders.show', $s['order']))
            ->assertOk()
            ->assertSee('Correct this outcome')
            ->assertSee('Record re-delivery')
            ->assertSee('Void outcome')
            ->assertSee('Resolve quantity that will not be issued');

        $this->service()->voidOutcome($s['business'], $s['order'], $s['user'], (int) $failed->id, ['reason' => 'Wrong order']);

        $this->asMember($s)
            ->get(route('orders.show', $s['order']))
            ->assertOk()
            ->assertSee('Voided')
            ->assertSee('corrects #'.$failed->id);
    }

    private function redeliver(array $s, int $failedOutcomeId, int $itemId, int $quantity, ?CarbonImmutable $occurredAt = null): DeliveryCorrectionResult
    {
        return $this->service()->recordRedelivery($s['business'], $s['order'], $s['user'], $failedOutcomeId, [
            'lines' => [['order_item_id' => $itemId, 'quantity' => $quantity]],
            'occurred_at' => $occurredAt ?? CarbonImmutable::now(),
            'reason' => 'Re-delivered',
        ]);
    }

    private function assertDeliveryError(string $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected DeliveryOutcomeException [{$code}].");
        } catch (DeliveryOutcomeException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * @param  list<int>  $fulfil  quantities to issue per line (line A ordered 2, line B ordered 1)
     * @return array{user: User, business: Business, order: Order, variants: list<ProductVariant>}
     */
    private function scenario(string $suffix = '', array $fulfil = [2, 1], bool $withClid = true): array
    {
        $slug = 'dlv-'.($suffix !== '' ? $suffix : 'main').'-'.uniqid();
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => 'Delivery '.$suffix, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');
        $waba = (string) (4440000000000 + crc32($slug) % 100000);

        $whatsapp = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-'.$slug,
            'display_name' => 'WA '.$slug,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'EAAG-wa-token', 'phone_number_id' => 'phone-'.$slug],
            'provider_metadata' => ['waba_id' => $waba],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'external_id' => '9477'.random_int(1000000, 9999999),
            'platform_connection_id' => $whatsapp->id,
            'status' => ConversationStatus::AiHandling->value,
        ]);

        if ($withClid) {
            app(ConversationAttributionService::class)->captureWhatsAppReferral($conversation, [
                'source_type' => 'ad',
                'source_id' => '1234567890',
                'ctwa_clid' => 'ARAkCLIDdelivery',
            ]);
        }

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'DLV-P-'.$slug,
            'name' => 'Delivery Product',
            'is_active' => true,
        ]);

        $variants = [];
        foreach (['A' => '1500.00', 'B' => '500.00'] as $code => $price) {
            $variant = ProductVariant::query()->create([
                'product_id' => $product->id,
                'sku' => 'DLV-V'.$code.'-'.$slug,
                'name' => 'Variant '.$code,
                'price' => $price,
                'is_available' => true,
            ]);
            app(StockMovementService::class)->openingBalance($business, $variant, [
                'quantity' => 10,
                'idempotency_key' => 'dlv-open-'.$code.'-'.$slug,
            ]);
            $variants[] = $variant;
        }

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variants[0]->id, 'quantity' => 2],
                ['product_variant_id' => $variants[1]->id, 'quantity' => 1],
            ],
            'conversation_id' => $conversation->id,
            'customer_name' => 'Buyer',
            'delivery_fee_amount' => '350.00',
            'user' => $user,
            'idempotency_key' => 'dlv-order-'.$slug,
        ]);
        $order = app(OrderService::class)->confirm($business, $order, $user);

        $items = $order->items()->orderBy('id')->get()->values();
        $lines = [];
        foreach ($fulfil as $index => $quantity) {
            if ($quantity > 0) {
                $lines[] = ['order_item_id' => $items[$index]->id, 'quantity' => $quantity];
            }
        }
        if ($lines !== []) {
            app(FulfilmentService::class)->fulfil($business, $order, $user, ['lines' => $lines]);
        }

        $connection = app(MetaMarketingConnectionService::class)->connect($business, [
            'access_token' => 'EAAGdeliveryToken'.$suffix,
            'ad_account_id' => 'act_999',
        ]);
        $connection->forceFill([
            'capi_dataset_id' => self::DATASET,
            'capi_waba_id' => $waba,
            'capi_dataset_verified_at' => now(),
            'capi_enabled' => true,
            'capi_enabled_at' => now(),
        ])->save();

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

    /**
     * @param  list<int>  $quantities
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $s, array $quantities, array $overrides = []): array
    {
        $lines = [];
        foreach ($this->items($s) as $index => $item) {
            $lines[] = ['order_item_id' => $item->id, 'quantity' => (string) ($quantities[$index] ?? 0)];
        }

        return array_merge([
            'outcome' => 'delivered',
            'lines' => $lines,
            'occurred_at' => now('Asia/Colombo')->format('Y-m-d\TH:i'),
            'idempotency_key' => (string) str()->uuid(),
        ], $overrides);
    }

    /**
     * @param  ?list<array{order_item_id: int, quantity: int}>  $lines
     * @return array<string, mixed>
     */
    private function input(array $s, ?array $lines, string $outcome = 'delivered', ?string $reason = null, ?CarbonImmutable $occurredAt = null): array
    {
        return [
            'outcome' => $outcome,
            'source' => DeliverySource::Staff,
            'actor' => $s['user'],
            'lines' => $lines ?? array_map(
                fn (OrderItem $item): array => ['order_item_id' => $item->id, 'quantity' => $item->awaitingDeliveryOutcomeQuantity()],
                array_values(array_filter($this->items($s), fn (OrderItem $item): bool => $item->awaitingDeliveryOutcomeQuantity() > 0)),
            ),
            'occurred_at' => $occurredAt ?? CarbonImmutable::now(),
            'reason' => $reason,
        ];
    }

    private function stockOf(ProductVariant $variant): int
    {
        return (int) StockMovement::query()->where('product_variant_id', $variant->id)->sum('quantity_delta');
    }

    private function service(): OrderDeliveryService
    {
        return app(OrderDeliveryService::class);
    }

    private function asMember(array $s): static
    {
        return $this->actingAs($s['user'])->withSession([BusinessContext::SESSION_KEY => $s['business']->id]);
    }
}
