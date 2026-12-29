<?php

namespace Tests\Feature\Attribution;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Jobs\DispatchMetaConversionEvent;
use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Attribution\Services\DeliveredOrderConversionRecorder;
use App\Domain\Attribution\Services\MetaConversionDispatcher;
use App\Domain\Attribution\Services\MetaConversionsSettingsService;
use App\Domain\Attribution\Services\MetaMarketingConnectionService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use ArrayObject;
use DateTimeInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Stage 3 — delivered-order conversion outbox + Meta Conversions API worker.
 *
 * All Meta responses here are mocked with Http::fake(); nothing in this file
 * proves real Meta acceptance or attribution.
 */
class MetaConversionsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'EAAGcapiSecretToken123';

    private const CLID = 'ARAkCLIDsecretValue987';

    private const WABA = '1110001110001';

    private const DATASET = '2220002220002';

    private const EVENTS_URL = 'graph.facebook.com/v21.0/'.self::DATASET.'/events';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.graph_version' => 'v21.0',
            'meta.capi.enabled' => true,
            'meta.capi.max_attempts' => 3,
            'meta.capi.backoff_seconds' => [60, 300],
            'meta.capi.lease_seconds' => 300,
            'meta.capi.max_event_age_hours' => 168,
            'meta.capi.test_event_code' => null,
        ]);
    }

    // ---------------------------------------------------------------------
    // Recording (domain hook) and idempotency
    // ---------------------------------------------------------------------

    public function test_delivered_order_records_one_purchase_event_and_sends_approved_payload(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1, 'fbtrace_id' => 'trace-1'], 200)]);

        $deliveredAt = now()->subHour();
        $event = $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], $deliveredAt);

        $this->assertNotNull($event);
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Sent, $event->status);
        $this->assertSame('Purchase', $event->event_name);
        $this->assertSame('order_delivered', $event->event_kind);
        $this->assertSame('3000.00', (string) $event->value, 'Line totals only; delivery fee excluded (LD-11).');
        $this->assertSame('LKR', $event->currency);
        $this->assertSame("sellora-{$s['business']->id}-order-{$s['order']->id}-order-delivered", $event->event_id);
        $this->assertSame(1, $event->attempts);
        $this->assertSame(['events_received' => 1, 'fbtrace_id' => 'trace-1'], $event->provider_response);
        $this->assertNull($event->claim_token);

        Http::assertSentCount(1);
        /** @var Request $request */
        [$request] = Http::recorded()->first();
        $this->assertSame('POST', $request->method());
        $this->assertStringContainsString(self::EVENTS_URL, $request->url());
        $this->assertStringNotContainsString(self::TOKEN, $request->url());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
        $this->assertSame([
            'data' => [[
                'event_name' => 'Purchase',
                'event_time' => $deliveredAt->getTimestamp(),
                'event_id' => "sellora-{$s['business']->id}-order-{$s['order']->id}-order-delivered",
                'action_source' => 'business_messaging',
                'messaging_channel' => 'whatsapp',
                'user_data' => [
                    'whatsapp_business_account_id' => self::WABA,
                    'ctwa_clid' => self::CLID,
                ],
                'custom_data' => [
                    'currency' => 'LKR',
                    'value' => 3000.0,
                    'order_id' => (string) $s['order']->id,
                ],
            ]],
        ], $request->data());

        $order = $s['order']->fresh();
        $this->assertSame(OrderStatus::Confirmed, $order->status, 'Recording a conversion never changes order state.');
    }

    public function test_repeated_delivery_hook_calls_create_one_event_and_one_send(): void
    {
        $s = $this->scenario();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);

        $first = $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now());
        $second = $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now()->addMinute());
        $third = $this->recorder()->recordDeliveredOrder($s['business'], $s['order']->fresh(), now());

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->id, $third->id);
        $this->assertSame(1, MetaConversionEvent::query()->count());
        Http::assertSentCount(1);
    }

    public function test_concurrent_insert_race_resolves_to_the_existing_event(): void
    {
        $s = $this->scenario();
        Queue::fake();

        $businessId = (int) $s['business']->id;
        $orderId = (int) $s['order']->id;
        $competitorId = null;
        $raced = false;

        // Another request commits the same logical event after our existence
        // check but before our insert (the recorder reads order_items in between).
        DB::listen(function (QueryExecuted $query) use (&$competitorId, &$raced, $businessId, $orderId): void {
            if ($raced || ! str_contains($query->sql, 'order_items')) {
                return;
            }
            $raced = true;
            $competitorId = DB::table('meta_conversion_events')->insertGetId([
                'business_id' => $businessId,
                'order_id' => $orderId,
                'event_kind' => MetaConversionEvent::KIND_ORDER_DELIVERED,
                'event_name' => MetaConversionEvent::EVENT_PURCHASE,
                'event_id' => MetaConversionEvent::eventIdFor($businessId, $orderId, MetaConversionEvent::KIND_ORDER_DELIVERED),
                'status' => 'pending',
                'value' => '3000.00',
                'currency' => 'LKR',
                'event_time' => now(),
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $event = $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now());

        $this->assertTrue($raced);
        $this->assertNotNull($event);
        $this->assertSame($competitorId, $event->id);
        $this->assertSame(1, MetaConversionEvent::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_database_rejects_duplicate_logical_event_and_event_id(): void
    {
        $s = $this->scenario();
        Queue::fake();
        $event = $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now());

        $row = $event->only(['business_id', 'order_id', 'event_kind', 'event_name', 'currency']) + [
            'status' => 'pending', 'value' => '1.00', 'event_time' => now(), 'attempts' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ];

        foreach ([
            $row + ['event_id' => 'different-id'],
            array_merge($row, ['event_kind' => 'other_kind', 'event_id' => $event->event_id]),
        ] as $duplicate) {
            try {
                DB::transaction(fn () => DB::table('meta_conversion_events')->insert($duplicate));
                $this->fail('Duplicate conversion event was accepted by the database.');
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rolled_back_delivery_transaction_leaves_no_event_and_no_job(): void
    {
        $s = $this->scenario();
        Queue::fake();

        try {
            DB::transaction(function () use ($s): void {
                $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now());
                throw new RuntimeException('delivery workflow failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, MetaConversionEvent::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_send_job_is_queued_only_after_the_delivery_transaction_commits(): void
    {
        $s = $this->scenario();
        Queue::fake();

        DB::transaction(function () use ($s): void {
            $this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now());
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(DispatchMetaConversionEvent::class, 1);
    }

    public function test_nothing_is_recorded_when_not_eligible(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('other');
        Queue::fake();

        // Cross-business: order of another tenant passed with this business.
        $this->assertNull($this->recorder()->recordDeliveredOrder($s['business'], $other['order'], now()));

        // Unconfirmed order.
        $draft = app(OrderService::class)->createDraft($s['business'], [
            'items' => [['product_variant_id' => $s['variant']->id, 'quantity' => 1]],
            'user' => $s['user'],
            'idempotency_key' => 'capi-draft',
        ]);
        $this->assertNull($this->recorder()->recordDeliveredOrder($s['business'], $draft, now()));

        // Business has not opted in.
        $s['connection']->forceFill(['capi_enabled' => false])->save();
        $this->assertNull($this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now()));
        $s['connection']->forceFill(['capi_enabled' => true])->save();

        // Meta Ads Manager module disabled for this business.
        $this->setModules($s['business'], ['meta_ads_manager' => false]);
        $this->assertNull($this->recorder()->recordDeliveredOrder($s['business'], $s['order'], now()));

        $this->assertSame(0, MetaConversionEvent::query()->count());
        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------------
    // Worker reliability
    // ---------------------------------------------------------------------

    public function test_retryable_errors_back_off_and_then_fail_when_exhausted(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);

        Http::fakeSequence(self::EVENTS_URL)
            ->push(['error' => ['code' => 4, 'message' => 'rate limited']], 429)
            ->push(['error' => ['message' => 'unavailable']], 503)
            ->push(['error' => ['message' => 'unavailable']], 503);

        $this->dispatcher()->dispatch($event->id);
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::RetryScheduled, $event->status);
        $this->assertSame('rate_limited', $event->last_error_code);
        $this->assertSame(1, $event->attempts);
        $this->assertEqualsWithDelta(now()->addSeconds(60)->getTimestamp(), $event->next_attempt_at->getTimestamp(), 2);

        // Not due yet: no send.
        $this->dispatcher()->dispatch($event->id);
        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->dispatcher()->dispatch($event->id);
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::RetryScheduled, $event->status);
        $this->assertSame('provider_unavailable', $event->last_error_code);
        $this->assertEqualsWithDelta(now()->addSeconds(300)->getTimestamp(), $event->next_attempt_at->getTimestamp(), 2);

        $this->travel(301)->seconds();
        $this->dispatcher()->dispatch($event->id);
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Failed, $event->status);
        $this->assertSame('retry_exhausted', $event->status_reason);
        $this->assertSame(3, $event->attempts);
        $this->assertNotNull($event->failed_at);
        Http::assertSentCount(3);
    }

    public function test_network_failure_before_connection_is_retryable(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to graph.facebook.com port 443'));

        $this->dispatcher()->dispatch($event->id);

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::RetryScheduled, $event->status);
        $this->assertSame('network_unreachable', $event->last_error_code);
    }

    public function test_invalid_token_fails_permanently_and_flags_the_connection_without_leaking_token(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake([self::EVENTS_URL => Http::response([
            'error' => ['code' => 190, 'message' => 'Invalid OAuth access token '.self::TOKEN],
        ], 401)]);

        $this->dispatcher()->dispatch($event->id);

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Failed, $event->status);
        $this->assertSame('permanent_error', $event->status_reason);
        $this->assertSame('invalid_token', $event->last_error_code);
        $this->assertStringNotContainsString(self::TOKEN, (string) $event->last_error);

        $connection = $s['connection']->fresh();
        $this->assertNotNull($connection->capi_last_error);
        $this->assertStringNotContainsString(self::TOKEN, (string) $connection->capi_last_error);

        $this->dispatcher()->dispatch($event->id);
        Http::assertSentCount(1);
    }

    public function test_validation_rejection_fails_without_echoing_click_id(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake([self::EVENTS_URL => Http::response([
            'error' => ['code' => 100, 'message' => 'Invalid parameter ctwa_clid '.self::CLID],
        ], 400)]);

        $this->dispatcher()->dispatch($event->id);

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Failed, $event->status);
        $this->assertSame('rejected', $event->last_error_code);
        $this->assertStringNotContainsString(self::CLID, (string) $event->last_error);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function ambiguousOutcomes(): array
    {
        return [
            'server error' => ['server_error', 'provider_error'],
            'success without events_received' => ['no_events_received', 'unexpected_response'],
            'read timeout after send' => ['read_timeout', 'network_timeout'],
        ];
    }

    #[DataProvider('ambiguousOutcomes')]
    public function test_ambiguous_outcomes_require_action_and_are_never_resent(string $case, string $errorCode): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        $calls = 0;
        Http::fake(function () use ($case, &$calls) {
            $calls++;

            return match ($case) {
                'server_error' => Http::response(['error' => ['message' => 'oops']], 500),
                'no_events_received' => Http::response(['fbtrace_id' => 'x'], 200),
                'read_timeout' => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'),
            };
        });

        $this->dispatcher()->dispatch($event->id);
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::ActionRequired, $event->status);
        $this->assertSame('ambiguous_send', $event->status_reason);
        $this->assertSame($errorCode, $event->last_error_code);

        $this->travel(2)->hours();
        $this->artisan('sellora:meta-conversions:dispatch-due')->assertSuccessful();
        $this->dispatcher()->dispatch($event->id);

        $this->assertSame(MetaConversionEventStatus::ActionRequired, $event->fresh()->status);
        $this->assertSame(1, $calls, 'An ambiguous send must never be retried automatically.');
    }

    public function test_live_lease_is_skipped_and_expired_lease_requires_action(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake();

        $event->forceFill([
            'status' => MetaConversionEventStatus::Processing->value,
            'claim_token' => 'other-worker',
            'locked_until' => now()->addMinutes(4),
            'attempts' => 1,
        ])->save();

        $this->dispatcher()->dispatch($event->id);
        $this->assertSame(MetaConversionEventStatus::Processing, $event->fresh()->status);

        $this->travel(5)->minutes();
        $this->artisan('sellora:meta-conversions:dispatch-due')->assertSuccessful();

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::ActionRequired, $event->status);
        $this->assertSame('lease_expired', $event->status_reason);
        Http::assertNothingSent();
    }

    public function test_completion_is_discarded_when_the_claim_was_lost_mid_send(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);

        Http::fake(function () use ($event) {
            MetaConversionEvent::query()->whereKey($event->id)->update(['claim_token' => 'stolen-by-another-worker']);

            return Http::response(['events_received' => 1], 200);
        });

        $logs = $this->captureLogs();
        $this->dispatcher()->dispatch($event->id);

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Processing, $event->status);
        $this->assertSame('stolen-by-another-worker', $event->claim_token);
        $this->assertContains('meta_capi.claim_lost', array_column($logs->getArrayCopy(), 'message'));
    }

    public function test_gates_block_without_sending_and_sweeper_sends_after_recovery(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);

        config(['meta.capi.enabled' => false]);
        $this->dispatcher()->dispatch($event->id);
        $this->assertBlocked($event, 'platform_disabled');
        config(['meta.capi.enabled' => true]);

        $this->setModules($s['business'], ['meta_ads_manager' => false]);
        $this->travel(11)->minutes();
        $this->dispatcher()->dispatch($event->id);
        $this->assertBlocked($event, 'module_disabled');
        $this->setModules($s['business'], ['meta_ads_manager' => true]);

        $s['connection']->forceFill(['capi_dataset_verified_at' => null])->save();
        $this->travel(11)->minutes();
        $this->dispatcher()->dispatch($event->id);
        $this->assertBlocked($event, 'dataset_unverified');
        $s['connection']->forceFill(['capi_dataset_verified_at' => now()])->save();

        $s['connection']->forceFill(['capi_waba_id' => '9990009990009'])->save();
        $this->travel(11)->minutes();
        $this->dispatcher()->dispatch($event->id);
        $this->assertBlocked($event, 'waba_mismatch');
        $s['connection']->forceFill(['capi_waba_id' => self::WABA])->save();

        Http::assertNothingSent();

        // Blocked rows wait for their re-check time.
        $this->artisan('sellora:meta-conversions:dispatch-due')->assertSuccessful();
        Http::assertNothingSent();

        $this->travel(11)->minutes();
        $this->artisan('sellora:meta-conversions:dispatch-due')
            ->expectsOutputToContain('Queued 1')
            ->assertSuccessful();

        $this->assertSame(MetaConversionEventStatus::Sent, $event->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_event_without_observed_click_id_is_skipped(): void
    {
        $s = $this->scenario(withClid: false);
        $event = $this->pendingEvent($s);
        Http::fake();

        $this->dispatcher()->dispatch($event->id);

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Skipped, $event->status);
        $this->assertSame('no_permitted_identifier', $event->status_reason);
        Http::assertNothingSent();
    }

    public function test_event_older_than_meta_window_expires_without_sending(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s, now()->subHours(169));
        Http::fake();

        $this->dispatcher()->dispatch($event->id);

        $this->assertSame(MetaConversionEventStatus::Expired, $event->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_order_no_longer_confirmed_cancels_event(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake();
        Order::query()->whereKey($s['order']->id)->update(['status' => OrderStatus::Draft->value]);

        $this->dispatcher()->dispatch($event->id);

        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Cancelled, $event->status);
        $this->assertSame('order_not_eligible', $event->status_reason);
        Http::assertNothingSent();
    }

    public function test_test_event_code_is_sent_only_when_configured(): void
    {
        config(['meta.capi.test_event_code' => 'TEST12345']);
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);

        $this->dispatcher()->dispatch($event->id);

        Http::assertSent(fn (Request $r) => ($r->data()['test_event_code'] ?? null) === 'TEST12345');
    }

    // ---------------------------------------------------------------------
    // Tenant isolation
    // ---------------------------------------------------------------------

    public function test_event_never_uses_another_business_connection_dataset_or_token(): void
    {
        $a = $this->scenario('a');
        $b = $this->scenario('b');
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);

        $eventB = $this->pendingEvent($b);
        $b['connection']->delete();

        $this->dispatcher()->dispatch($eventB->id);

        $this->assertBlocked($eventB, 'connection_missing');
        Http::assertNothingSent();
        $this->assertNotNull($a['connection']->fresh());
    }

    public function test_settings_routes_ignore_client_supplied_business_and_scope_diagnostics(): void
    {
        $a = $this->scenario('a', optIn: false);
        $b = $this->scenario('b');
        $this->pendingEvent($b);

        // A foreign business id in the header or body is rejected outright.
        $this->asMember($a)
            ->withHeader(BusinessContext::HEADER_NAME, (string) $b['business']->id)
            ->post(route('integrations.meta-ads.conversions.dataset'), ['capi_dataset_id' => '3330003330003'])
            ->assertForbidden();
        $this->flushHeaders();

        $this->asMember($a)
            ->post(route('integrations.meta-ads.conversions.dataset'), [
                'capi_dataset_id' => '3330003330003',
                'business_id' => $b['business']->id,
            ])
            ->assertForbidden();
        $this->assertSame(self::DATASET, $a['connection']->fresh()->capi_dataset_id);

        // Client-supplied WABA / verification fields are ignored.
        $this->asMember($a)
            ->post(route('integrations.meta-ads.conversions.dataset'), [
                'capi_dataset_id' => '3330003330003',
                'capi_waba_id' => $b['waba'],
                'capi_dataset_verified_at' => now()->toIso8601String(),
            ])
            ->assertRedirect(route('integrations.meta-ads.show'));

        $this->assertSame('3330003330003', $a['connection']->fresh()->capi_dataset_id);
        $this->assertNull($a['connection']->fresh()->capi_dataset_verified_at);
        $this->assertNull($a['connection']->fresh()->capi_waba_id);
        $this->assertSame(self::DATASET, $b['connection']->fresh()->capi_dataset_id);

        $diagnostics = app(MetaConversionsSettingsService::class)->diagnostics($a['business']);
        $this->assertSame([], $diagnostics['counts']);
        $this->assertSame([], $diagnostics['recent']);

        $this->asMember($a)->get(route('integrations.meta-ads.show'))
            ->assertOk()
            ->assertSee('Delivered-order conversions')
            ->assertDontSee(self::TOKEN)
            ->assertDontSee(self::CLID);
    }

    public function test_verify_uses_only_this_business_waba_and_token(): void
    {
        $a = $this->scenario('a', optIn: false, verified: false);
        $b = $this->scenario('b');

        Http::fake([
            'graph.facebook.com/v21.0/'.$a['waba'].'/dataset' => Http::response(['id' => self::DATASET], 200),
            '*' => Http::response(['error' => ['message' => 'unexpected']], 500),
        ]);

        $this->asMember($a)->post(route('integrations.meta-ads.conversions.verify'))
            ->assertRedirect(route('integrations.meta-ads.show'));

        $connection = $a['connection']->fresh();
        $this->assertNotNull($connection->capi_dataset_verified_at);
        $this->assertSame($a['waba'], $connection->capi_waba_id);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), $a['waba'].'/dataset')
            && ! str_contains($r->url(), $b['waba'])
            && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN.'a'));
    }

    public function test_verify_rejects_dataset_not_linked_to_this_business_waba(): void
    {
        $a = $this->scenario('a', optIn: false, verified: false);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => '5550005550005'], 200)]);

        $this->asMember($a)->post(route('integrations.meta-ads.conversions.verify'))
            ->assertSessionHasErrors('capi');

        $connection = $a['connection']->fresh();
        $this->assertNull($connection->capi_dataset_verified_at);
        $this->assertNull($connection->capi_waba_id);

        $this->asMember($a)->post(route('integrations.meta-ads.conversions.enable'), ['capi_attestation' => '1'])
            ->assertSessionHasErrors('capi');
        $this->assertFalse((bool) $a['connection']->fresh()->capi_enabled);
    }

    // ---------------------------------------------------------------------
    // Opt-in, opt-out and entitlements
    // ---------------------------------------------------------------------

    public function test_opt_in_requires_attestation_and_opt_out_cancels_unsent_but_keeps_history(): void
    {
        $s = $this->scenario(optIn: false);

        $this->asMember($s)->post(route('integrations.meta-ads.conversions.enable'))
            ->assertSessionHasErrors('capi_attestation');
        $this->assertFalse((bool) $s['connection']->fresh()->capi_enabled);

        $this->asMember($s)->post(route('integrations.meta-ads.conversions.enable'), ['capi_attestation' => '1'])
            ->assertRedirect(route('integrations.meta-ads.show'));
        $connection = $s['connection']->fresh();
        $this->assertTrue((bool) $connection->capi_enabled);
        $this->assertSame($s['user']->id, $connection->capi_enabled_by_user_id);

        $pending = $this->pendingEvent($s);
        $sent = $this->pendingEvent($s, kind: 'historical_sent');
        $sent->forceFill(['status' => MetaConversionEventStatus::Sent->value, 'sent_at' => now()])->save();

        $this->asMember($s)->post(route('integrations.meta-ads.conversions.disable'))
            ->assertRedirect(route('integrations.meta-ads.show'));

        $this->assertFalse((bool) $s['connection']->fresh()->capi_enabled);
        $this->assertSame(MetaConversionEventStatus::Cancelled, $pending->fresh()->status);
        $this->assertSame('opt_in_withdrawn', $pending->fresh()->status_reason);
        $this->assertSame(MetaConversionEventStatus::Sent, $sent->fresh()->status);
        $this->assertSame(2, MetaConversionEvent::query()->count());
        $this->assertNotNull($s['connection']->fresh()->capi_dataset_id, 'Opt-out keeps the connection and dataset.');
    }

    public function test_disabled_meta_ads_module_blocks_conversion_settings_routes(): void
    {
        $s = $this->scenario(optIn: false);
        $this->setModules($s['business'], ['meta_ads_manager' => false]);

        foreach (['dataset', 'verify', 'enable', 'disable'] as $action) {
            $this->asMember($s)->post(route('integrations.meta-ads.conversions.'.$action), [
                'capi_dataset_id' => self::DATASET,
                'capi_attestation' => '1',
            ])->assertForbidden();
        }

        $this->assertFalse((bool) $s['connection']->fresh()->capi_enabled);
    }

    public function test_reconnecting_meta_marketing_requires_dataset_reverification(): void
    {
        $s = $this->scenario();

        app(MetaMarketingConnectionService::class)->connect($s['business'], [
            'access_token' => 'EAAGrotatedToken',
            'ad_account_id' => 'act_123',
        ]);

        $this->assertNull($s['connection']->fresh()->capi_dataset_verified_at);
    }

    // ---------------------------------------------------------------------
    // Privacy and observability
    // ---------------------------------------------------------------------

    public function test_logs_and_stored_rows_never_contain_token_or_click_id(): void
    {
        $logs = $this->captureLogs();

        $ok = $this->scenario('ok');
        Http::fake([self::EVENTS_URL => Http::sequence()
            ->push(['events_received' => 1], 200)
            ->push(['error' => ['code' => 190, 'message' => 'bad token '.self::TOKEN.'bad']], 401),
        ]);
        $this->recorder()->recordDeliveredOrder($ok['business'], $ok['order'], now());

        $bad = $this->scenario('bad');
        $this->dispatcher()->dispatch($this->pendingEvent($bad)->id);

        $this->assertNotEmpty($logs->getArrayCopy());
        $serializedLogs = json_encode($logs->getArrayCopy());
        $serializedRows = json_encode(MetaConversionEvent::query()->get()->map->getAttributes());
        $serializedConnections = json_encode(MetaMarketingConnection::query()->get(['capi_last_error', 'capi_dataset_id', 'capi_waba_id']));

        foreach ([self::TOKEN, self::CLID] as $secret) {
            $this->assertStringNotContainsString($secret, $serializedLogs);
            $this->assertStringNotContainsString($secret, $serializedRows);
            $this->assertStringNotContainsString($secret, $serializedConnections);
        }
    }

    public function test_status_command_reports_counts_and_kill_switch(): void
    {
        $s = $this->scenario();
        $this->pendingEvent($s);
        config(['meta.capi.enabled' => false]);

        $this->artisan('sellora:meta-conversions:status', ['--business' => $s['business']->id])
            ->expectsOutputToContain('kill switch (META_CAPI_ENABLED): off')
            ->expectsOutputToContain('pending')
            ->assertSuccessful();
    }

    public function test_requeue_requires_explicit_confirmation_and_only_recovers_parked_events(): void
    {
        $s = $this->scenario();
        $event = $this->pendingEvent($s);
        $event->forceFill([
            'status' => MetaConversionEventStatus::ActionRequired->value,
            'status_reason' => 'ambiguous_send',
            'attempts' => 1,
        ])->save();
        Http::fake([self::EVENTS_URL => Http::response(['events_received' => 1], 200)]);

        $this->artisan('sellora:meta-conversions:requeue', ['event' => $event->id])->assertFailed();
        $this->assertSame(MetaConversionEventStatus::ActionRequired, $event->fresh()->status);
        Http::assertNothingSent();

        $this->artisan('sellora:meta-conversions:requeue', ['event' => $event->id, '--confirm-not-received' => true])
            ->assertSuccessful();
        $this->assertSame(MetaConversionEventStatus::Sent, $event->fresh()->status);
        Http::assertSentCount(1);

        $this->artisan('sellora:meta-conversions:requeue', ['event' => $event->id, '--confirm-not-received' => true])
            ->assertFailed();
        Http::assertSentCount(1);
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * @return array{user: User, business: Business, order: Order, variant: ProductVariant, connection: MetaMarketingConnection, whatsapp: PlatformConnection, waba: string}
     */
    private function scenario(string $suffix = '', bool $withClid = true, bool $optIn = true, bool $verified = true): array
    {
        $slug = 'capi-'.($suffix !== '' ? $suffix : 'main').'-'.uniqid();
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => 'CAPI '.$suffix, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        // Each tenant gets its own WABA; the main scenario uses self::WABA.
        $waba = $suffix === '' ? self::WABA : (string) (4440000000000 + crc32($suffix) % 100000);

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
                'ctwa_clid' => self::CLID,
            ]);
        }

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'CAPI-P-'.$slug,
            'name' => 'CAPI Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'CAPI-V-'.$slug,
            'name' => 'Default',
            'price' => '1500.00',
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 10,
            'idempotency_key' => 'capi-open-'.$slug,
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 2]],
            'conversation_id' => $conversation->id,
            'customer_name' => 'Buyer',
            'delivery_fee_amount' => '350.00',
            'user' => $user,
            'idempotency_key' => 'capi-order-'.$slug,
        ]);
        $order = app(OrderService::class)->confirm($business, $order, $user);

        // The recorder requires every line to carry an explicit terminal delivery
        // outcome. Issue stock for real, then set the delivered counter directly so
        // OrderDeliveryService does not invoke the recorder during the fixture.
        $item = $order->items()->firstOrFail();
        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
        ]);
        $item->refresh()->forceFill(['delivered_quantity' => 2])->save();

        $connection = app(MetaMarketingConnectionService::class)->connect($business, [
            'access_token' => self::TOKEN.$suffix,
            'ad_account_id' => 'act_999',
        ]);
        $connection->forceFill([
            'capi_dataset_id' => self::DATASET,
            'capi_waba_id' => $verified ? $waba : null,
            'capi_dataset_verified_at' => $verified ? now() : null,
            'capi_enabled' => $optIn,
            'capi_enabled_at' => $optIn ? now() : null,
        ])->save();

        return [
            'user' => $user,
            'business' => $business,
            'order' => $order->fresh(),
            'variant' => $variant,
            'connection' => $connection->fresh(),
            'whatsapp' => $whatsapp,
            'waba' => $waba,
        ];
    }

    /**
     * @param  array{business: Business, order: Order}  $s
     */
    private function pendingEvent(array $s, ?DateTimeInterface $eventTime = null, string $kind = MetaConversionEvent::KIND_ORDER_DELIVERED): MetaConversionEvent
    {
        return MetaConversionEvent::query()->create([
            'business_id' => $s['business']->id,
            'order_id' => $s['order']->id,
            'event_kind' => $kind,
            'event_name' => MetaConversionEvent::EVENT_PURCHASE,
            'event_id' => MetaConversionEvent::eventIdFor((int) $s['business']->id, (int) $s['order']->id, $kind),
            'status' => MetaConversionEventStatus::Pending->value,
            'value' => '3000.00',
            'currency' => 'LKR',
            'event_time' => $eventTime ?? now()->subMinutes(5),
        ]);
    }

    private function assertBlocked(MetaConversionEvent $event, string $reason): void
    {
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Blocked, $event->status, $reason);
        $this->assertSame($reason, $event->status_reason);
        $this->assertNotNull($event->next_attempt_at);
    }

    private function captureLogs(): ArrayObject
    {
        $logs = new ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use ($logs): void {
            $logs->append(['message' => $log->message, 'context' => $log->context]);
        });

        return $logs;
    }

    private function recorder(): DeliveredOrderConversionRecorder
    {
        return app(DeliveredOrderConversionRecorder::class);
    }

    private function dispatcher(): MetaConversionDispatcher
    {
        return app(MetaConversionDispatcher::class);
    }

    /**
     * @param  array<string, bool>  $modules
     */
    private function setModules(Business $business, array $modules): void
    {
        $admin = User::factory()->platformAdmin()->create();
        app(ModuleEntitlementService::class)->update($business, $modules, $admin);
    }

    /**
     * @param  array{user: User, business: Business}  $s
     */
    private function asMember(array $s): static
    {
        return $this->actingAs($s['user'])->withSession([BusinessContext::SESSION_KEY => $s['business']->id]);
    }
}
