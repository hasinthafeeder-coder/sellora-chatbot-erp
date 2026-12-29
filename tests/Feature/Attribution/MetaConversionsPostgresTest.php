<?php

namespace Tests\Feature\Attribution;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Attribution\Services\MetaMarketingConnectionService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Services\OrderDeliveryService;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventStatus;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Models\FeederWebhookEvent;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL concurrency checks for the Meta conversion outbox.
 *
 * Skipped unless RUN_POSTGRES_TESTS=1 and sellora_testing is reachable.
 * Meta responses are faked inside each worker process.
 */
#[Group('postgres')]
class MetaConversionsPostgresTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_DATABASE = 'sellora_testing';

    private const WABA = '1110001110001';

    /**
     * Concurrent worker processes must observe committed fixture rows.
     *
     * @var array<int, string>
     */
    protected array $connectionsToTransact = [];

    /** @var array<string, string|null> */
    private array $originalEnv = [];

    private bool $postgresReady = false;

    protected function setUp(): void
    {
        if (getenv('RUN_POSTGRES_TESTS') !== '1') {
            parent::setUp();
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL Meta conversion concurrency.');
        }

        if (! $this->configurePostgresTestingDatabase()) {
            parent::setUp();
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        parent::setUp();
        $this->postgresReady = true;
    }

    protected function tearDown(): void
    {
        $this->restoreOriginalEnv();
        parent::tearDown();
    }

    public function test_concurrent_delivery_hook_calls_create_exactly_one_event(): void
    {
        $order = $this->confirmedAttributedOrder();

        $outputs = $this->runWorkers(8, fn (int $i) => ['record', (string) $order->id, (string) $i]);

        $ids = array_unique(array_map(
            fn (string $out) => preg_match('/id=(\d+)/', $out, $m) ? $m[1] : 'none',
            $outputs,
        ));

        $this->assertCount(1, $ids, 'Every concurrent caller must resolve to the same event: '.implode(' | ', $outputs));
        $this->assertSame(1, MetaConversionEvent::query()->where('order_id', $order->id)->count());
    }

    public function test_concurrent_dispatch_workers_send_an_event_once(): void
    {
        $order = $this->confirmedAttributedOrder();

        $event = MetaConversionEvent::query()->create([
            'business_id' => $order->business_id,
            'order_id' => $order->id,
            'event_kind' => MetaConversionEvent::KIND_ORDER_DELIVERED,
            'event_name' => MetaConversionEvent::EVENT_PURCHASE,
            'event_id' => MetaConversionEvent::eventIdFor((int) $order->business_id, (int) $order->id, MetaConversionEvent::KIND_ORDER_DELIVERED),
            'status' => MetaConversionEventStatus::Pending->value,
            'value' => '3000.00',
            'currency' => 'LKR',
            'event_time' => now()->subMinutes(5),
        ]);

        $outputs = $this->runWorkers(6, fn (int $i) => ['dispatch', (string) $event->id, (string) $i]);

        $sends = array_sum(array_map(
            fn (string $out) => preg_match('/sends=(\d+)/', $out, $m) ? (int) $m[1] : 0,
            $outputs,
        ));

        $this->assertSame(1, $sends, 'Exactly one worker may call Meta: '.implode(' | ', $outputs));
        $event->refresh();
        $this->assertSame(MetaConversionEventStatus::Sent, $event->status);
        $this->assertSame(1, $event->attempts);
    }

    public function test_concurrent_staff_deliveries_never_exceed_issued_quantity_and_record_one_purchase(): void
    {
        $order = $this->confirmedAttributedOrder();
        $order->items()->update(['delivered_quantity' => 0]);
        $userId = (int) $order->confirmed_by_user_id;

        $outputs = $this->runWorkers(
            6,
            fn (int $i) => ['deliver', (string) $order->id, (string) $i, (string) $userId, '1'],
            'tests/Support/delivery_concurrency_worker.php',
        );

        $ok = count(array_filter($outputs, fn (string $out) => str_contains($out, 'result=ok')));
        $rejected = count(array_filter($outputs, fn (string $out) => str_contains($out, 'code=quantity_exceeds_eligible')));

        $this->assertSame(2, $ok, 'Exactly the two issued units can be delivered: '.implode(' | ', $outputs));
        $this->assertSame(4, $rejected, implode(' | ', $outputs));
        $this->assertSame(2, (int) $order->items()->first()->delivered_quantity);
        $this->assertSame(2, OrderDeliveryOutcome::query()->where('order_id', $order->id)->count());

        $event = MetaConversionEvent::query()->where('order_id', $order->id)->sole();
        $this->assertSame('3000.00', (string) $event->value);
    }

    public function test_concurrent_feeder_event_processing_applies_once(): void
    {
        $order = $this->confirmedAttributedOrder();
        $order->items()->update(['delivered_quantity' => 0]);

        $connection = FeederConnection::query()->create([
            'business_id' => $order->business_id,
            'grant_uuid' => (string) Str::uuid(),
            'grant_token' => 'grant-'.Str::random(16),
            'feeder_company_uuid' => (string) Str::uuid(),
            'environment_namespace' => 'test',
            'external_tenant_id' => 'tenant-pg',
            'status' => FeederConnectionStatus::Connected->value,
            'authorized_at' => now(),
        ]);
        $event = FeederWebhookEvent::query()->create([
            'feeder_connection_id' => $connection->id,
            'business_id' => $order->business_id,
            'external_event_id' => 'evt-pg-1',
            'event_type' => 'order.delivered',
            'status' => FeederWebhookEventStatus::Accepted->value,
            'order_reference' => (string) $order->id,
            'payload' => [
                'event_id' => 'evt-pg-1',
                'event_type' => 'order.delivered',
                'occurred_at' => now()->subMinute()->toIso8601String(),
                'order_reference' => (string) $order->id,
            ],
            'payload_hash' => hash('sha256', 'evt-pg-1'),
            'received_at' => now(),
        ]);

        $outputs = $this->runWorkers(
            6,
            fn (int $i) => ['feeder-process', (string) $event->id, (string) $i],
            'tests/Support/delivery_concurrency_worker.php',
        );

        $this->assertSame(1, OrderDeliveryOutcome::query()->where('order_id', $order->id)->count(), implode(' | ', $outputs));
        $event->refresh();
        $this->assertSame(FeederWebhookEventStatus::Processed, $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertSame(2, (int) $order->items()->first()->delivered_quantity);
        $this->assertSame(1, MetaConversionEvent::query()->where('order_id', $order->id)->count());
    }

    public function test_concurrent_voids_of_one_outcome_apply_once_and_cancel_the_unsent_purchase(): void
    {
        Queue::fake();
        $order = $this->confirmedAttributedOrder(forceDelivered: false);
        $outcome = $this->deliverAll($order);
        $this->assertSame(MetaConversionEventStatus::Pending, MetaConversionEvent::query()->where('order_id', $order->id)->sole()->status);

        $outputs = $this->runWorkers(
            6,
            fn (int $i) => ['void', (string) $outcome->id, (string) $i, (string) $order->confirmed_by_user_id],
            'tests/Support/delivery_concurrency_worker.php',
        );

        $this->assertSame(1, count(array_filter($outputs, fn (string $out) => str_contains($out, 'result=ok'))), implode(' | ', $outputs));
        $this->assertSame(5, count(array_filter($outputs, fn (string $out) => preg_match('/code=(already_voided|already_corrected)/', $out) === 1)), implode(' | ', $outputs));
        $this->assertSame(1, OrderDeliveryOutcome::query()->where('order_id', $order->id)->where('outcome', 'voided')->count());
        $this->assertSame(0, (int) $order->items()->first()->delivered_quantity);

        $event = MetaConversionEvent::query()->where('order_id', $order->id)->sole();
        $this->assertSame(MetaConversionEventStatus::Cancelled, $event->status);
        $this->assertSame('delivery_corrected', $event->status_reason);
    }

    public function test_void_racing_the_dispatcher_never_hides_a_sent_purchase(): void
    {
        Queue::fake();
        $order = $this->confirmedAttributedOrder(forceDelivered: false);
        $outcome = $this->deliverAll($order);
        $event = MetaConversionEvent::query()->where('order_id', $order->id)->sole();
        $userId = (string) $order->confirmed_by_user_id;

        $outputs = $this->runMixedWorkers([
            ['tests/Support/meta_conversion_concurrency_worker.php', ['dispatch', (string) $event->id, '1']],
            ['tests/Support/delivery_concurrency_worker.php', ['void', (string) $outcome->id, '2', $userId]],
            ['tests/Support/meta_conversion_concurrency_worker.php', ['dispatch', (string) $event->id, '3']],
            ['tests/Support/delivery_concurrency_worker.php', ['void', (string) $outcome->id, '4', $userId]],
        ]);

        $sends = array_sum(array_map(fn (string $out) => preg_match('/sends=(\d+)/', $out, $m) ? (int) $m[1] : 0, $outputs));
        $event->refresh();

        $this->assertSame(1, OrderDeliveryOutcome::query()->where('order_id', $order->id)->where('outcome', 'voided')->count(), implode(' | ', $outputs));
        $this->assertSame(0, (int) $order->items()->first()->delivered_quantity);
        $this->assertLessThanOrEqual(1, $sends, implode(' | ', $outputs));

        if ($event->status === MetaConversionEventStatus::Cancelled) {
            $this->assertSame(0, $sends, 'A cancelled event must never have been sent: '.implode(' | ', $outputs));
        } else {
            $this->assertContains($event->status, [MetaConversionEventStatus::Sent, MetaConversionEventStatus::Processing], implode(' | ', $outputs));
            $this->assertSame(1, StaffInboxItem::query()->where('order_id', $order->id)->where('reason', 'conversion_already_sent')->count(), 'A sent or in-flight Purchase is preserved and flagged for review.');
        }
    }

    public function test_concurrent_resolutions_never_exceed_unissued_quantity(): void
    {
        Queue::fake();
        $order = $this->confirmedAttributedOrder(issue: 0, forceDelivered: false);

        $outputs = $this->runWorkers(
            6,
            fn (int $i) => ['resolve', (string) $order->id, (string) $i, (string) $order->confirmed_by_user_id, '1'],
            'tests/Support/delivery_concurrency_worker.php',
        );

        $this->assertSame(2, count(array_filter($outputs, fn (string $out) => str_contains($out, 'result=ok'))), implode(' | ', $outputs));
        $this->assertSame(4, count(array_filter($outputs, fn (string $out) => str_contains($out, 'code=quantity_exceeds_unissued'))), implode(' | ', $outputs));
        $this->assertSame(2, (int) $order->items()->first()->resolved_unfulfilled_quantity);
        $this->assertSame(0, MetaConversionEvent::query()->where('order_id', $order->id)->count(), 'Nothing delivered: no Purchase.');
    }

    public function test_concurrent_redeliveries_never_exceed_the_failed_quantity(): void
    {
        Queue::fake();
        $order = $this->confirmedAttributedOrder(forceDelivered: false);
        $failed = $this->deliverAll($order, 'failed');

        $outputs = $this->runWorkers(
            6,
            fn (int $i) => ['redeliver', (string) $failed->id, (string) $i, (string) $order->confirmed_by_user_id, '1'],
            'tests/Support/delivery_concurrency_worker.php',
        );

        $this->assertSame(2, count(array_filter($outputs, fn (string $out) => str_contains($out, 'result=ok'))), implode(' | ', $outputs));
        $this->assertSame(4, count(array_filter($outputs, fn (string $out) => str_contains($out, 'code=quantity_exceeds_failed'))), implode(' | ', $outputs));
        $item = $order->items()->first();
        $this->assertSame([2, 0], [(int) $item->delivered_quantity, (int) $item->failed_delivery_quantity]);

        // The first re-delivery completes the order (1 delivered + 1 failed) and records a
        // 1 × 1500 Purchase; the second changes its value, so the unsent event is cancelled
        // and, one event per order, not replaced.
        $event = MetaConversionEvent::query()->where('order_id', $order->id)->sole();
        $this->assertSame('1500.00', (string) $event->value);
        $this->assertSame(MetaConversionEventStatus::Cancelled, $event->status);
        $this->assertSame('delivery_corrected', $event->status_reason);
    }

    private function deliverAll(Order $order, string $outcome = 'delivered'): OrderDeliveryOutcome
    {
        config(['meta.graph_version' => 'v21.0', 'meta.capi.enabled' => true]);
        $business = Business::query()->findOrFail($order->business_id);

        return app(OrderDeliveryService::class)->recordOutcome($business, $order, [
            'outcome' => $outcome,
            'source' => DeliverySource::Staff,
            'actor' => User::query()->findOrFail($order->confirmed_by_user_id),
            'lines' => [['order_item_id' => $order->items()->first()->id, 'quantity' => 2]],
            'occurred_at' => now()->subMinute(),
            'reason' => $outcome === 'failed' ? 'Customer unavailable' : null,
        ]);
    }

    /**
     * @param  list<array{0: string, 1: list<string>}>  $workers  [script, args]
     * @return list<string>
     */
    private function runMixedWorkers(array $workers): array
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $env = $this->workerEnvironment();
        $processes = [];
        foreach ($workers as [$script, $args]) {
            $process = new Process(array_merge([PHP_BINARY, base_path($script)], $args), base_path(), $env);
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $outputs = [];
        $failures = [];
        foreach ($processes as $index => $process) {
            $exit = $process->wait();
            $out = trim($process->getOutput());
            if ($exit !== 0) {
                $failures[] = sprintf('worker %d exit=%d out=%s err=%s', $index + 1, $exit, $out, trim($process->getErrorOutput()));
            }
            $outputs[] = $out;
        }

        $this->assertSame([], $failures, implode("\n", $failures));

        return $outputs;
    }

    /**
     * @param  callable(int): list<string>  $args
     * @return list<string>
     */
    private function runWorkers(int $count, callable $args, string $script = 'tests/Support/meta_conversion_concurrency_worker.php'): array
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $env = $this->workerEnvironment();
        $processes = [];
        for ($i = 1; $i <= $count; $i++) {
            $process = new Process(
                array_merge([PHP_BINARY, base_path($script)], $args($i)),
                base_path(),
                $env,
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $outputs = [];
        $failures = [];
        foreach ($processes as $index => $process) {
            $exit = $process->wait();
            $out = trim($process->getOutput());
            if ($exit !== 0) {
                $failures[] = sprintf('worker %d exit=%d out=%s err=%s', $index + 1, $exit, $out, trim($process->getErrorOutput()));
            }
            $outputs[] = $out;
        }

        $this->assertSame([], $failures, implode("\n", $failures));

        return $outputs;
    }

    private function confirmedAttributedOrder(int $issue = 2, bool $forceDelivered = true): Order
    {
        $slug = 'capi-pg-'.uniqid();
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => 'CAPI PG', 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        $whatsapp = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-'.$slug,
            'display_name' => 'WA '.$slug,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'EAAG-wa-token', 'phone_number_id' => 'phone-'.$slug],
            'provider_metadata' => ['waba_id' => self::WABA],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'external_id' => '94771234567',
            'platform_connection_id' => $whatsapp->id,
            'status' => ConversationStatus::AiHandling->value,
        ]);
        app(ConversationAttributionService::class)->captureWhatsAppReferral($conversation, [
            'source_type' => 'ad',
            'source_id' => '1234567890',
            'ctwa_clid' => 'clid-pg',
        ]);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'CAPI-PG-P-'.$slug,
            'name' => 'CAPI PG Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'CAPI-PG-V-'.$slug,
            'name' => 'Default',
            'price' => '1500.00',
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 10,
            'idempotency_key' => 'capi-pg-open-'.$slug,
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 2]],
            'conversation_id' => $conversation->id,
            'user' => $user,
            'idempotency_key' => 'capi-pg-order-'.$slug,
        ]);
        $order = app(OrderService::class)->confirm($business, $order, $user);

        // The recorder requires every line to carry an explicit terminal delivery outcome.
        $item = $order->items()->firstOrFail();
        if ($issue > 0) {
            app(FulfilmentService::class)->fulfil($business, $order, $user, [
                'lines' => [['order_item_id' => $item->id, 'quantity' => $issue]],
            ]);
        }
        if ($forceDelivered) {
            $item->refresh()->forceFill(['delivered_quantity' => 2])->save();
        }

        $connection = app(MetaMarketingConnectionService::class)->connect($business, [
            'access_token' => 'EAAGpgToken',
            'ad_account_id' => 'act_999',
        ]);
        $connection->forceFill([
            'capi_dataset_id' => '2220002220002',
            'capi_waba_id' => self::WABA,
            'capi_dataset_verified_at' => now(),
            'capi_enabled' => true,
            'capi_enabled_at' => now(),
        ])->save();

        return $order->fresh();
    }

    private function configurePostgresTestingDatabase(): bool
    {
        if (! extension_loaded('pdo_pgsql')) {
            return false;
        }

        $envFile = $this->readDotEnvCredentials();
        $appHost = (string) ($_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: ($envFile['DB_HOST'] ?? '127.0.0.1'));
        $appPort = (string) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: ($envFile['DB_PORT'] ?? '5432'));
        $appUser = (string) ($_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: ($envFile['DB_USERNAME'] ?? 'postgres'));
        $appPassword = (string) ($_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: ($envFile['DB_PASSWORD'] ?? ''));

        try {
            $pdo = new PDO(
                sprintf('pgsql:host=%s;port=%s;dbname=postgres', $appHost, $appPort),
                $appUser,
                $appPassword,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );

            $exists = $pdo->query("SELECT 1 FROM pg_database WHERE datname = '".self::TEST_DATABASE."'")->fetchColumn();
            if (! $exists) {
                $pdo->exec('CREATE DATABASE '.self::TEST_DATABASE);
            }
        } catch (\Throwable) {
            return false;
        }

        $this->originalEnv = [
            'DB_CONNECTION' => $_ENV['DB_CONNECTION'] ?? null,
            'DB_DATABASE' => $_ENV['DB_DATABASE'] ?? null,
            'DB_URL' => $_ENV['DB_URL'] ?? null,
            'DB_HOST' => $_ENV['DB_HOST'] ?? null,
            'DB_PORT' => $_ENV['DB_PORT'] ?? null,
            'DB_USERNAME' => $_ENV['DB_USERNAME'] ?? null,
            'DB_PASSWORD' => $_ENV['DB_PASSWORD'] ?? null,
        ];

        $this->forceEnv([
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => self::TEST_DATABASE,
            'DB_URL' => '',
            'DB_HOST' => $appHost,
            'DB_PORT' => $appPort,
            'DB_USERNAME' => $appUser,
            'DB_PASSWORD' => $appPassword,
        ]);

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function workerEnvironment(): array
    {
        $env = [];
        foreach (array_merge($_SERVER, $_ENV) as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value) || is_bool($value))) {
                $env[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        $env['APP_ENV'] = 'testing';
        $env['DB_CONNECTION'] = 'pgsql';
        $env['DB_DATABASE'] = self::TEST_DATABASE;
        $env['DB_URL'] = '';
        $env['DB_HOST'] = (string) ($_ENV['DB_HOST'] ?? '127.0.0.1');
        $env['DB_PORT'] = (string) ($_ENV['DB_PORT'] ?? '5432');
        $env['DB_USERNAME'] = (string) ($_ENV['DB_USERNAME'] ?? 'postgres');
        $env['DB_PASSWORD'] = (string) ($_ENV['DB_PASSWORD'] ?? '');

        return $env;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function forceEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private function restoreOriginalEnv(): void
    {
        if ($this->originalEnv === []) {
            return;
        }

        foreach ($this->originalEnv as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);

                continue;
            }

            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $this->originalEnv = [];
    }

    /**
     * @return array<string, string>
     */
    private function readDotEnvCredentials(): array
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'.env';
        if (! is_file($path)) {
            return [];
        }

        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if (! in_array($key, ['DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD'], true)) {
                continue;
            }

            $values[$key] = trim($value, " \t\"'");
        }

        return $values;
    }
}
