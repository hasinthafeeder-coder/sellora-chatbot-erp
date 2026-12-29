<?php

namespace Tests\Feature\Integrations;

use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventStatus;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Models\FeederWebhookEvent;
use App\Domain\Integrations\Feeder\Services\FeederWebhookEventProcessor;
use App\Domain\Integrations\Feeder\Support\FeederCanonicalRequest;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\StaffInbox\Enums\StaffInboxItemType;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stage 4 — inbound Feeder delivery webhook (contract V1, spec §5.4).
 *
 * Requests are signed locally with the documented scheme; nothing here proves
 * that a real Feeder deployment sends or accepts these events.
 */
class FeederWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'sellora-client';

    private const SECRET = 'feeder-webhook-test-secret';

    private const PATH = '/integrations/feeder/webhook';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'feeder.client_id' => self::CLIENT_ID,
            'feeder.client_secret' => 'outbound-secret-not-used-here',
            'feeder.webhook_enabled' => true,
            'feeder.webhook_secret' => self::SECRET,
            'feeder.webhook_timestamp_tolerance_seconds' => 300,
        ]);
    }

    public function test_disabled_webhook_returns_404_and_stores_nothing(): void
    {
        config(['feeder.webhook_enabled' => false]);
        $s = $this->scenario();

        $this->send($s, $this->payload($s))->assertNotFound();

        $this->assertSame(0, FeederWebhookEvent::query()->count());
    }

    public function test_delivered_event_is_stored_then_applied_through_the_shared_service(): void
    {
        $s = $this->scenario();
        $movementsBefore = StockMovement::query()->count();

        $this->send($s, $this->payload($s))->assertStatus(202)->assertJson(['status' => 'accepted']);

        $event = FeederWebhookEvent::query()->sole();
        $this->assertSame(FeederWebhookEventStatus::Processed, $event->status);
        $this->assertSame((int) $s['business']->id, (int) $event->business_id);
        $this->assertSame((int) $s['order']->id, (int) $event->order_id);
        $this->assertNotNull($event->processed_at);

        $outcome = OrderDeliveryOutcome::query()->sole();
        $this->assertSame(DeliverySource::Feeder, $outcome->source);
        $this->assertSame(DeliveryOutcome::Delivered, $outcome->outcome);
        $this->assertSame((int) $s['connection']->id, (int) $outcome->feeder_connection_id);
        $this->assertNull($outcome->recorded_by_user_id);

        $order = $s['order']->fresh('items');
        $this->assertSame(2, (int) $order->items->first()->delivered_quantity);
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame($movementsBefore, StockMovement::query()->count());
    }

    public function test_retry_with_identical_body_is_a_duplicate_and_applied_once(): void
    {
        $s = $this->scenario();
        $body = json_encode($this->payload($s));

        $this->sendRaw($s, $body)->assertStatus(202)->assertJson(['status' => 'accepted']);
        $this->sendRaw($s, $body)->assertStatus(202)->assertJson(['status' => 'duplicate']);

        $this->assertSame(1, FeederWebhookEvent::query()->count());
        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
    }

    public function test_reused_event_id_with_different_body_is_rejected_with_409(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s, ['note' => 'first']))->assertStatus(202);
        $this->send($s, $this->payload($s, ['note' => 'second']))->assertStatus(409);

        $this->assertSame(1, FeederWebhookEvent::query()->count());
    }

    public function test_authentication_failures_return_401_and_store_nothing(): void
    {
        $s = $this->scenario();
        $body = json_encode($this->payload($s));

        $this->sendRaw($s, $body, ['X-Feeder-Signature' => str_repeat('a', 64)])->assertUnauthorized();
        $this->sendRaw($s, $body, ['X-Feeder-Client-Id' => 'someone-else'])->assertUnauthorized();
        $this->sendRaw($s, $body, [], timestamp: (string) (time() - 3600))->assertUnauthorized();
        $this->sendRaw($s, $body, ['X-Feeder-Grant' => 'wrong-grant-token'])->assertUnauthorized();
        $this->sendRaw($s, $body, ['X-Feeder-Grant' => ''])->assertUnauthorized();

        $nonce = Str::random(32);
        $this->sendRaw($s, json_encode($this->payload($s, ['event_id' => 'evt-nonce-1'])), [], nonce: $nonce)->assertStatus(202);
        $this->sendRaw($s, json_encode($this->payload($s, ['event_id' => 'evt-nonce-2'])), [], nonce: $nonce)->assertUnauthorized();

        $this->assertSame(1, FeederWebhookEvent::query()->count());
    }

    public function test_signature_matches_the_published_known_answer_vector(): void
    {
        $body = '{"event_id":"evt-kat-1","event_type":"order.delivered","grant_uuid":"00000000-0000-4000-8000-000000000001","occurred_at":"2026-12-25T10:00:00+05:30","order_reference":"123"}';
        $canonical = FeederCanonicalRequest::build('1798185600', 'nonce_0123456789abcdef', 'post', self::PATH, $body);

        $this->assertSame(
            "1798185600\nnonce_0123456789abcdef\nPOST\n/integrations/feeder/webhook\n1de51873616c828e4ae2670b18fb123fe237ab7088f5b29f1719f87a8ccc8fb7",
            $canonical,
        );
        $this->assertSame(
            '07617c57b6cd79b1d14cdcf402c816f4b8fe9df6cd7a9e31f661514d0dc458bb',
            FeederCanonicalRequest::sign(self::SECRET, $canonical),
        );
    }

    public function test_signature_binds_the_exact_path_and_query(): void
    {
        $s = $this->scenario();
        $body = json_encode($this->payload($s));
        $headers = $this->signedHeaders($s, $body);

        $this->call('POST', self::PATH.'?replay=1', [], [], [], $this->server($headers), $body)->assertUnauthorized();

        $this->assertSame(0, FeederWebhookEvent::query()->count());
    }

    public function test_byte_identical_signed_request_cannot_be_replayed(): void
    {
        $s = $this->scenario();
        $body = json_encode($this->payload($s));
        $headers = $this->signedHeaders($s, $body);

        $this->call('POST', self::PATH, [], [], [], $this->server($headers), $body)->assertStatus(202);
        $this->call('POST', self::PATH, [], [], [], $this->server($headers), $body)->assertUnauthorized();

        $this->assertSame(1, FeederWebhookEvent::query()->count());
        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
    }

    public function test_omitted_lines_on_partially_issued_order_go_to_review_and_explicit_lines_still_apply(): void
    {
        $s = $this->scenario(fulfil: 1);
        $itemId = (int) $s['order']->items()->first()->id;

        $this->send($s, $this->payload($s, ['event_id' => 'evt-omitted']))->assertStatus(202);

        $omitted = FeederWebhookEvent::query()->where('external_event_id', 'evt-omitted')->sole();
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, $omitted->status);
        $this->assertSame('order_not_fully_issued', $omitted->error_code);
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
        $this->assertSame(1, StaffInboxItem::query()->where('type', StaffInboxItemType::DeliveryReview->value)->count());

        $this->send($s, $this->payload($s, ['event_id' => 'evt-explicit', 'lines' => [['order_item_id' => $itemId, 'quantity' => 1]]]))->assertStatus(202);

        $item = $s['order']->items()->first();
        $this->assertSame(1, (int) $item->delivered_quantity);
        $this->assertSame(1, $item->outstandingQuantity());
        $this->assertFalse($s['order']->fresh('items')->isDeliveryComplete());
        $this->assertSame(FeederWebhookEventStatus::Processed, FeederWebhookEvent::query()->where('external_event_id', 'evt-explicit')->value('status'));
    }

    public function test_omitted_lines_after_a_prior_outcome_go_to_review(): void
    {
        $s = $this->scenario();
        $itemId = (int) $s['order']->items()->first()->id;

        $this->send($s, $this->payload($s, ['event_id' => 'evt-part', 'lines' => [['order_item_id' => $itemId, 'quantity' => 1]]]))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-rest']))->assertStatus(202);

        $rest = FeederWebhookEvent::query()->where('external_event_id', 'evt-rest')->sole();
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, $rest->status);
        $this->assertSame('prior_delivery_outcome', $rest->error_code);
        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
        $this->assertSame(1, (int) $s['order']->items()->first()->delivered_quantity);
    }

    public function test_omitted_lines_while_another_event_for_the_order_is_unresolved_go_to_review(): void
    {
        $s = $this->scenario();
        $itemId = (int) $s['order']->items()->first()->id;

        $this->send($s, $this->payload($s, ['event_id' => 'evt-bad', 'lines' => [['order_item_id' => $itemId, 'quantity' => 5]]]))->assertStatus(202);
        $this->assertSame('quantity_exceeds_eligible', FeederWebhookEvent::query()->where('external_event_id', 'evt-bad')->value('error_code'));

        $this->send($s, $this->payload($s, ['event_id' => 'evt-omitted']))->assertStatus(202);

        $this->assertSame('unresolved_delivery_event', FeederWebhookEvent::query()->where('external_event_id', 'evt-omitted')->value('error_code'));
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    public function test_out_of_order_omitted_line_events_both_go_to_review_without_guessing(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s, ['event_id' => 'evt-first', 'event_type' => 'order.delivery_failed']))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-second']))->assertStatus(202);

        $processor = app(FeederWebhookEventProcessor::class);
        $second = FeederWebhookEvent::query()->where('external_event_id', 'evt-second')->sole();
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, $processor->process((int) $second->id));
        $this->assertSame('unresolved_delivery_event', $second->fresh()->error_code);

        $first = FeederWebhookEvent::query()->where('external_event_id', 'evt-first')->sole();
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, $processor->process((int) $first->id));
        $this->assertSame('unresolved_delivery_event', $first->fresh()->error_code);

        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
        $this->assertSame([0, 0], [(int) $s['order']->items()->first()->delivered_quantity, (int) $s['order']->items()->first()->failed_delivery_quantity]);
    }

    public function test_omitted_lines_never_cross_into_another_business_order(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');

        $this->send($s, $this->payload($s, ['event_id' => 'evt-cross', 'order_reference' => (string) $other['order']->id]))->assertStatus(202);

        $this->assertSame('order_not_found', FeederWebhookEvent::query()->sole()->error_code);
        $this->assertSame(0, (int) $other['order']->items()->first()->delivered_quantity);
    }

    public function test_expired_grant_is_rejected_and_stores_nothing(): void
    {
        $s = $this->scenario();
        $s['connection']->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->send($s, $this->payload($s))->assertUnauthorized();
        $this->assertSame(0, FeederWebhookEvent::query()->count());

        $s['connection']->forceFill(['expires_at' => now()->addDay()])->save();
        $this->send($s, $this->payload($s))->assertStatus(202);
    }

    public function test_grant_expiring_before_processing_is_ignored(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s))->assertStatus(202);
        $s['connection']->forceFill(['expires_at' => now()->subSecond()])->save();

        $status = app(FeederWebhookEventProcessor::class)->process((int) FeederWebhookEvent::query()->sole()->id);

        $this->assertSame(FeederWebhookEventStatus::Ignored, $status);
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    public function test_production_requires_a_dedicated_webhook_secret(): void
    {
        $s = $this->scenario();
        $this->app['env'] = 'production';

        try {
            config(['feeder.webhook_secret' => '']);
            $this->send($s, $this->payload($s, ['event_id' => 'evt-no-secret']))->assertNotFound();

            config(['feeder.webhook_secret' => 'outbound-secret-not-used-here']);
            $this->send($s, $this->payload($s, ['event_id' => 'evt-shared-secret']))->assertNotFound();

            config(['feeder.webhook_secret' => self::SECRET]);
            $this->send($s, $this->payload($s, ['event_id' => 'evt-dedicated']))->assertStatus(202);
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(['evt-dedicated'], FeederWebhookEvent::query()->pluck('external_event_id')->all());
    }

    public function test_non_production_falls_back_to_the_client_secret_only_when_no_webhook_secret_is_set(): void
    {
        $s = $this->scenario();
        config(['feeder.webhook_secret' => '', 'feeder.client_secret' => self::SECRET]);

        $this->send($s, $this->payload($s))->assertStatus(202);
    }

    public function test_nonce_is_stored_durably_and_survives_a_cache_flush(): void
    {
        $s = $this->scenario();
        $nonce = Str::random(32);

        $this->sendRaw($s, json_encode($this->payload($s, ['event_id' => 'evt-a'])), [], nonce: $nonce)->assertStatus(202);
        $this->assertSame(1, DB::table('feeder_webhook_nonces')->count());

        Cache::flush();

        $this->sendRaw($s, json_encode($this->payload($s, ['event_id' => 'evt-b'])), [], nonce: $nonce)->assertUnauthorized();
        $this->assertSame(1, FeederWebhookEvent::query()->count());
    }

    public function test_unsigned_requests_never_consume_a_nonce(): void
    {
        $s = $this->scenario();
        $nonce = Str::random(32);
        $body = json_encode($this->payload($s));

        $this->sendRaw($s, $body, ['X-Feeder-Signature' => str_repeat('b', 64)], nonce: $nonce)->assertUnauthorized();
        $this->assertSame(0, DB::table('feeder_webhook_nonces')->count());

        $this->sendRaw($s, $body, [], nonce: $nonce)->assertStatus(202);
    }

    public function test_known_answer_vector_is_accepted_end_to_end(): void
    {
        $s = $this->scenario();
        $s['connection']->forceFill(['grant_uuid' => '00000000-0000-4000-8000-000000000001'])->save();
        Queue::fake();
        $this->travelTo(CarbonImmutable::createFromTimestamp(1798185600));

        $body = '{"event_id":"evt-kat-1","event_type":"order.delivered","grant_uuid":"00000000-0000-4000-8000-000000000001","occurred_at":"2026-12-25T10:00:00+05:30","order_reference":"123"}';
        $headers = [
            'X-Feeder-Client-Id' => self::CLIENT_ID,
            'X-Feeder-Timestamp' => '1798185600',
            'X-Feeder-Nonce' => 'nonce_0123456789abcdef',
            'X-Feeder-Signature' => '07617c57b6cd79b1d14cdcf402c816f4b8fe9df6cd7a9e31f661514d0dc458bb',
            'X-Feeder-Grant' => $s['grant'],
        ];

        $this->call('POST', self::PATH, [], [], [], $this->server($headers), $body)->assertStatus(202);
        $this->call('POST', self::PATH, [], [], [], $this->server($headers), $body)->assertUnauthorized();
        $this->assertSame('evt-kat-1', FeederWebhookEvent::query()->sole()->external_event_id);
    }

    public function test_scheduled_sweep_processes_only_accepted_events_and_audits_manual_retries(): void
    {
        $s = $this->scenario();
        Queue::fake();
        $itemId = (int) $s['order']->items()->first()->id;

        $this->send($s, $this->payload($s, ['event_id' => 'evt-accepted', 'lines' => [['order_item_id' => $itemId, 'quantity' => 1]]]))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-failed', 'lines' => [['order_item_id' => $itemId, 'quantity' => 1]]]))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-review', 'lines' => [['order_item_id' => $itemId, 'quantity' => 1]]]))->assertStatus(202);
        FeederWebhookEvent::query()->where('external_event_id', 'evt-failed')->update(['status' => FeederWebhookEventStatus::Failed->value]);
        FeederWebhookEvent::query()->where('external_event_id', 'evt-review')->update(['status' => FeederWebhookEventStatus::ReviewRequired->value]);
        FeederWebhookEvent::query()->update(['received_at' => now()->subMinutes(20)]);

        $this->artisan('sellora:feeder-webhooks:process-pending')->assertSuccessful();

        $statuses = FeederWebhookEvent::query()->pluck('status', 'external_event_id')->map->value->all();
        $this->assertSame('processed', $statuses['evt-accepted']);
        $this->assertSame('failed', $statuses['evt-failed'], 'Failed events are never retried automatically.');
        $this->assertSame('review_required', $statuses['evt-review'], 'Review items are never retried.');
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'feeder.webhook.manual_retry')->count());

        $this->artisan('sellora:feeder-webhooks:process-pending --include-failed')->assertSuccessful();

        $this->assertSame(FeederWebhookEventStatus::Processed, FeederWebhookEvent::query()->where('external_event_id', 'evt-failed')->value('status'));
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, FeederWebhookEvent::query()->where('external_event_id', 'evt-review')->value('status'));
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'feeder.webhook.manual_retry')->count());
        $this->assertSame(2, (int) $s['order']->items()->first()->delivered_quantity);
    }

    public function test_sweep_skips_recent_accepted_events_and_prunes_expired_nonces(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s))->assertStatus(202);
        DB::table('feeder_webhook_nonces')->insert(['nonce_hash' => str_repeat('e', 64), 'expires_at' => now()->subMinute(), 'created_at' => now()->subHour()]);

        $this->artisan('sellora:feeder-webhooks:process-pending')->assertSuccessful();

        $this->assertSame(FeederWebhookEventStatus::Accepted, FeederWebhookEvent::query()->sole()->status, 'Newer than --older-than: left for the queue.');
        $this->assertSame(0, DB::table('feeder_webhook_nonces')->where('nonce_hash', str_repeat('e', 64))->count());
        $this->assertSame(1, DB::table('feeder_webhook_nonces')->count());
    }

    public function test_sweep_rechecks_state_under_the_row_lock(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s))->assertStatus(202);
        $event = FeederWebhookEvent::query()->sole();
        $event->forceFill(['status' => FeederWebhookEventStatus::Held->value, 'received_at' => now()->subHour()])->save();

        $status = app(FeederWebhookEventProcessor::class)->process((int) $event->id, [FeederWebhookEventStatus::Accepted]);

        $this->assertSame(FeederWebhookEventStatus::Held, $status, 'A held event is not processed by an accepted-only sweep.');
        $this->assertSame(0, (int) $event->fresh()->attempts);
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    public function test_tampered_body_fails_signature(): void
    {
        $s = $this->scenario();
        $body = json_encode($this->payload($s));
        $headers = $this->signedHeaders($s, $body);

        $this->call('POST', self::PATH, [], [], [], $this->server($headers), str_replace('"order.delivered"', '"order.cancelled"', $body))
            ->assertUnauthorized();

        $this->assertSame(0, FeederWebhookEvent::query()->count());
    }

    public function test_revoked_connection_is_rejected(): void
    {
        $s = $this->scenario();
        $s['connection']->forceFill(['status' => FeederConnectionStatus::Revoked->value, 'revoked_at' => now()])->save();

        $this->send($s, $this->payload($s))->assertUnauthorized();
        $this->assertSame(0, FeederWebhookEvent::query()->count());
    }

    public function test_malformed_payloads_return_422(): void
    {
        $s = $this->scenario();

        $this->sendRaw($s, '{not json')->assertStatus(422)->assertJson(['error' => 'invalid_payload']);
        $this->send($s, $this->payload($s, ['event_type' => 'order.refunded']))->assertStatus(422);
        $this->send($s, $this->payload($s, ['occurred_at' => '2026-12-25 10:00']))->assertStatus(422);
        $this->send($s, $this->payload($s, ['order_reference' => 'ABC']))->assertStatus(422);
        $this->send($s, $this->payload($s, ['lines' => [['order_item_id' => 1, 'quantity' => 0]]]))->assertStatus(422);
        $payload = $this->payload($s);
        unset($payload['event_id']);
        $this->send($s, $payload)->assertStatus(422);

        $this->assertSame(0, FeederWebhookEvent::query()->count());
    }

    public function test_cancelled_event_creates_review_item_without_touching_order_or_stock(): void
    {
        $s = $this->scenario();
        $movementsBefore = StockMovement::query()->count();

        $this->send($s, $this->payload($s, ['event_type' => 'order.cancelled']))->assertStatus(202);

        $event = FeederWebhookEvent::query()->sole();
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, $event->status);
        $this->assertSame('cancellation_reported', $event->error_code);

        $item = StaffInboxItem::query()->sole();
        $this->assertSame(StaffInboxItemType::DeliveryReview, $item->type);
        $this->assertSame((int) $s['order']->id, (int) $item->order_id);
        $this->assertSame((int) $s['business']->id, (int) $item->business_id);

        $order = $s['order']->fresh('items');
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
        $this->assertSame([0, 0], [(int) $order->items->first()->delivered_quantity, (int) $order->items->first()->failed_delivery_quantity]);
        $this->assertSame($movementsBefore, StockMovement::query()->count());
    }

    public function test_explicit_failure_event_records_failed_outcome_without_restock(): void
    {
        $s = $this->scenario();
        $movementsBefore = StockMovement::query()->count();

        $this->send($s, $this->payload($s, ['event_type' => 'order.delivery_failed']))->assertStatus(202);

        $outcome = OrderDeliveryOutcome::query()->sole();
        $this->assertSame(DeliveryOutcome::Failed, $outcome->outcome);
        $this->assertSame('reported_by_feeder', $outcome->reason);
        $this->assertSame(2, (int) $s['order']->items()->first()->failed_delivery_quantity);
        $this->assertSame($movementsBefore, StockMovement::query()->count());
        $this->assertSame(0, MetaConversionEvent::query()->count());
    }

    public function test_unknown_or_foreign_order_reference_goes_to_review_in_the_senders_business_only(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');

        $this->send($s, $this->payload($s, ['event_id' => 'evt-foreign', 'order_reference' => (string) $other['order']->id]))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-missing', 'order_reference' => '#999999']))->assertStatus(202);

        $this->assertSame(2, FeederWebhookEvent::query()->where('status', FeederWebhookEventStatus::ReviewRequired->value)
            ->where('error_code', 'order_not_found')->count());
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
        $this->assertSame(0, (int) $other['order']->items()->first()->delivered_quantity);
        $this->assertSame(2, StaffInboxItem::query()->where('business_id', $s['business']->id)->count());
        $this->assertSame(0, StaffInboxItem::query()->where('business_id', $other['business']->id)->count());
    }

    public function test_payload_business_identifiers_are_ignored(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');

        $this->send($s, $this->payload($s, ['business_id' => $other['business']->id, 'tenant_id' => 'x']))->assertStatus(202);

        $this->assertSame((int) $s['business']->id, (int) FeederWebhookEvent::query()->sole()->business_id);
        $this->assertArrayNotHasKey('business_id', FeederWebhookEvent::query()->sole()->payload);
    }

    public function test_invalid_quantities_and_conflicting_out_of_order_events_go_to_review(): void
    {
        $s = $this->scenario();
        $itemId = (int) $s['order']->items()->first()->id;

        $this->send($s, $this->payload($s, ['event_id' => 'evt-too-many', 'lines' => [['order_item_id' => $itemId, 'quantity' => 3]]]))->assertStatus(202);
        $this->assertSame('quantity_exceeds_eligible', FeederWebhookEvent::query()->where('external_event_id', 'evt-too-many')->value('error_code'));

        $this->send($s, $this->payload($s, ['event_id' => 'evt-failed', 'event_type' => 'order.delivery_failed', 'lines' => [['order_item_id' => $itemId, 'quantity' => 2]]]))->assertStatus(202);
        $this->assertSame(FeederWebhookEventStatus::Processed, FeederWebhookEvent::query()->where('external_event_id', 'evt-failed')->value('status'));

        $this->send($s, $this->payload($s, ['event_id' => 'evt-late-delivered', 'lines' => [['order_item_id' => $itemId, 'quantity' => 2]]]))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-late-omitted']))->assertStatus(202);

        $late = FeederWebhookEvent::query()->where('external_event_id', 'evt-late-delivered')->sole();
        $this->assertSame(FeederWebhookEventStatus::ReviewRequired, $late->status);
        $this->assertSame('quantity_exceeds_eligible', $late->error_code);
        $this->assertSame('prior_delivery_outcome', FeederWebhookEvent::query()->where('external_event_id', 'evt-late-omitted')->value('error_code'));
        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
        $this->assertSame(0, (int) $s['order']->items()->first()->delivered_quantity);
    }

    public function test_occurred_at_outside_window_goes_to_review(): void
    {
        $s = $this->scenario();
        $lines = [['order_item_id' => (int) $s['order']->items()->first()->id, 'quantity' => 2]];

        $this->send($s, $this->payload($s, ['event_id' => 'evt-old', 'occurred_at' => now()->subDays(8)->toIso8601String(), 'lines' => $lines]))->assertStatus(202);
        $this->send($s, $this->payload($s, ['event_id' => 'evt-future', 'occurred_at' => now()->addHour()->toIso8601String(), 'lines' => $lines]))->assertStatus(202);

        $this->assertSame('occurred_at_too_old', FeederWebhookEvent::query()->where('external_event_id', 'evt-old')->value('error_code'));
        $this->assertSame('occurred_at_in_future', FeederWebhookEvent::query()->where('external_event_id', 'evt-future')->value('error_code'));
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    public function test_module_disabled_holds_events_until_reprocessed_after_reenable(): void
    {
        $s = $this->scenario();
        $this->setModules($s['business'], ['feeder_integration' => false]);

        $this->send($s, $this->payload($s))->assertStatus(202);

        $event = FeederWebhookEvent::query()->sole();
        $this->assertSame(FeederWebhookEventStatus::Held, $event->status);
        $this->assertSame('module_disabled', $event->error_code);
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());

        $this->artisan('sellora:feeder-webhooks:process-pending')->assertSuccessful();
        $this->assertSame(FeederWebhookEventStatus::Held, $event->fresh()->status, 'Held events are only retried on request.');

        $this->artisan('sellora:feeder-webhooks:process-pending --include-held')->assertSuccessful();
        $this->assertSame(FeederWebhookEventStatus::Held, $event->fresh()->status, 'Still disabled: still held.');

        $this->setModules($s['business'], ['feeder_integration' => true]);
        app()->forgetScopedInstances();
        $this->artisan('sellora:feeder-webhooks:process-pending --include-held')->assertSuccessful();

        $this->assertSame(FeederWebhookEventStatus::Processed, $event->fresh()->status);
        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
    }

    public function test_stored_event_processed_later_and_reprocessing_is_a_noop(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s))->assertStatus(202);
        $event = FeederWebhookEvent::query()->sole();
        $this->assertSame(FeederWebhookEventStatus::Accepted, $event->status, 'Persisted before asynchronous processing.');

        $processor = app(FeederWebhookEventProcessor::class);
        $this->assertSame(FeederWebhookEventStatus::Processed, $processor->process((int) $event->id));
        $this->assertSame(FeederWebhookEventStatus::Processed, $processor->process((int) $event->id));

        $this->assertSame(1, OrderDeliveryOutcome::query()->count());
        $this->assertSame(1, $event->fresh()->attempts);
    }

    public function test_connection_revoked_before_processing_is_ignored(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $this->send($s, $this->payload($s))->assertStatus(202);
        $s['connection']->forceFill(['status' => FeederConnectionStatus::Revoked->value, 'revoked_at' => now()])->save();

        $status = app(FeederWebhookEventProcessor::class)->process((int) FeederWebhookEvent::query()->sole()->id);

        $this->assertSame(FeederWebhookEventStatus::Ignored, $status);
        $this->assertSame(0, OrderDeliveryOutcome::query()->count());
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * @return array{business: Business, order: Order, connection: FeederConnection, grant: string, user: User}
     */
    private function scenario(string $suffix = '', int $fulfil = 2): array
    {
        $slug = 'fdw-'.($suffix !== '' ? $suffix : 'main').'-'.uniqid();
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => 'Feeder '.$suffix, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'FDW-P-'.$slug,
            'name' => 'Feeder Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'FDW-V-'.$slug,
            'name' => 'Default',
            'price' => '1200.00',
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 10,
            'idempotency_key' => 'fdw-open-'.$slug,
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 2]],
            'user' => $user,
            'idempotency_key' => 'fdw-order-'.$slug,
        ]);
        $order = app(OrderService::class)->confirm($business, $order, $user);
        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $order->items()->first()->id, 'quantity' => $fulfil]],
        ]);

        $grant = 'grant-token-'.Str::random(24);
        $connection = FeederConnection::query()->create([
            'business_id' => $business->id,
            'grant_uuid' => (string) Str::uuid(),
            'grant_token' => $grant,
            'feeder_company_uuid' => (string) Str::uuid(),
            'environment_namespace' => 'test',
            'external_tenant_id' => 'tenant-'.$slug,
            'status' => FeederConnectionStatus::Connected->value,
            'authorized_at' => now(),
        ]);

        return ['business' => $business, 'order' => $order->fresh(), 'connection' => $connection, 'grant' => $grant, 'user' => $user];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $s, array $overrides = []): array
    {
        return array_merge([
            'event_id' => 'evt-'.$s['order']->id.'-1',
            'event_type' => 'order.delivered',
            'grant_uuid' => $s['connection']->grant_uuid,
            'occurred_at' => now()->subMinutes(10)->toIso8601String(),
            'order_reference' => (string) $s['order']->id,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $s, array $payload): TestResponse
    {
        return $this->sendRaw($s, json_encode($payload));
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function sendRaw(array $s, string $body, array $overrides = [], ?string $timestamp = null, ?string $nonce = null): TestResponse
    {
        $headers = array_merge($this->signedHeaders($s, $body, $timestamp, $nonce), $overrides);

        return $this->call('POST', self::PATH, [], [], [], $this->server($headers), $body);
    }

    /**
     * @return array<string, string>
     */
    private function signedHeaders(array $s, string $body, ?string $timestamp = null, ?string $nonce = null): array
    {
        $timestamp ??= (string) time();
        $nonce ??= Str::random(32);
        $signature = FeederCanonicalRequest::sign(self::SECRET, FeederCanonicalRequest::build($timestamp, $nonce, 'POST', self::PATH, $body));

        return [
            'X-Feeder-Client-Id' => self::CLIENT_ID,
            'X-Feeder-Timestamp' => $timestamp,
            'X-Feeder-Nonce' => $nonce,
            'X-Feeder-Signature' => $signature,
            'X-Feeder-Grant' => $s['grant'],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function server(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }

    /**
     * @param  array<string, bool>  $modules
     */
    private function setModules(Business $business, array $modules): void
    {
        $admin = User::factory()->platformAdmin()->create();
        app(ModuleEntitlementService::class)->update($business, $modules, $admin);
    }
}
