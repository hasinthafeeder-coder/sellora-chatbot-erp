<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL concurrency verification for WhatsApp inbound AI recovery.
 *
 * Uses dedicated database sellora_testing. Spawns real worker processes so
 * locking/idempotency paths are exercised under concurrent DB sessions.
 *
 *   set RUN_POSTGRES_TESTS=1
 *   vendor/bin/phpunit --filter=WhatsAppInboundAiRecoveryPostgresTest
 */
#[Group('postgres')]
class WhatsAppInboundAiRecoveryPostgresTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const TEST_DATABASE = 'sellora_testing';

    private const TEST_ROLE = 'member';

    /**
     * Concurrent workers must observe committed fixtures.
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
            // Skip before Laravel RefreshDatabase boots the default sqlite test DB.
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL WhatsApp AI recovery concurrency.');
        }

        if (! $this->configurePostgresTestingDatabase()) {
            $this->markTestSkipped('PostgreSQL sellora_testing database is not reachable.');
        }

        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];

        parent::setUp();
        $this->postgresReady = true;

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.graph_version' => 'v21.0',
            'meta.http_timeout' => 10,
            'meta.whatsapp.customer_service_window_hours' => 24,
            'meta.whatsapp.fallback_template_name' => null,
            'meta.whatsapp.inbound_ai_job_max_tries' => 5,
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->postgresReady) {
            $this->restoreOriginalEnv();
            parent::tearDown();
            RefreshDatabaseState::$migrated = false;
            RefreshDatabaseState::$inMemoryConnections = [];

            return;
        }

        // Skipped before application boot — nothing to tear down.
    }

    public function test_concurrent_recovery_for_same_wamid_creates_one_assistant_and_one_bill(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertTrue(Schema::hasTable('messages'));
        $this->assertTrue(Schema::hasTable('ai_usage_ledger_entries'));
        $this->assertTrue(Schema::hasTable('platform_webhook_events'));

        $business = app(BusinessService::class)->create([
            'name' => 'PG WA Recovery Shop',
            'slug' => 'pg-wa-recovery-'.uniqid(),
        ]);
        $user = \App\Models\User::factory()->create();
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
        $this->assignPlan($business);
        $this->activateChatbot($business);

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-pg-conc',
            'display_name' => 'WA PG Conc',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'EAAG-test-token-pg',
                'phone_number_id' => 'phone-pg-conc',
            ],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);

        $wamid = 'wamid.PG_CONC_'.uniqid();
        $conversation = app(\App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94770001122');
        $conversation->forceFill([
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        // Inbound already persisted after a prior transient AI failure — recovery target.
        $customer = $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Need recovery',
            'provider_message_id' => $wamid,
            'metadata' => [
                'source' => 'whatsapp_webhook',
                'ai_error' => true,
                'ai_outcome' => 'timeout',
                'ai_retryable' => true,
            ],
        ]);

        $otherBusiness = app(BusinessService::class)->create([
            'name' => 'PG Unrelated Tenant',
            'slug' => 'pg-unrelated-'.uniqid(),
        ]);
        $unrelatedBefore = Message::query()->whereHas('conversation', function ($q) use ($otherBusiness): void {
            $q->where('business_id', $otherBusiness->id);
        })->count();

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'platform_connection_id' => $connection->id,
            'business_id' => $business->id,
            'dedupe_key' => 'whatsapp_business:pg-conc-'.uniqid(),
            'status' => 'failed',
            'payload' => $this->inboundPayload($wamid, 'Need recovery', 'phone-pg-conc'),
            'received_at' => now(),
            'error_message' => 'prior transient AI failure',
            'processed_at' => null,
        ]);

        $reply = 'PG concurrent recovered reply';
        $workers = 2;
        $processes = [];
        $workerEnv = $this->workerEnvironment();

        for ($i = 0; $i < $workers; $i++) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/whatsapp_inbound_ai_recovery_concurrency_worker.php'),
                (string) $event->id,
                $reply,
                '200',
            ], base_path(), $workerEnv);
            $process->setTimeout(90);
            $process->start();
            $processes[] = $process;
        }

        $failures = [];
        $outputs = [];
        foreach ($processes as $index => $process) {
            $exitCode = $process->wait();
            $outputs[] = trim($process->getOutput());
            if ($exitCode !== 0) {
                $failures[] = sprintf(
                    'worker %d exit=%d out=%s err=%s',
                    $index + 1,
                    $exitCode,
                    trim($process->getOutput()),
                    trim($process->getErrorOutput())
                );
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertCount(2, array_filter($outputs, fn (string $out): bool => str_contains($out, 'ok webhook_event_id=')));

        $this->assertSame(
            1,
            Message::query()->where('provider_message_id', $wamid)->where('role', 'customer')->count(),
            'Concurrent recovery must not duplicate the inbound customer message.'
        );
        $this->assertSame(
            1,
            Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('role', 'assistant')
                ->where('metadata->in_reply_to_message_id', $customer->id)
                ->where('metadata->outcome', 'success')
                ->count(),
            'Concurrent recovery must persist exactly one successful assistant reply.'
        );

        $assistant = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('role', 'assistant')
            ->where('metadata->outcome', 'success')
            ->first();
        $this->assertNotNull($assistant);
        $this->assertSame($reply, $assistant->content);

        $ledgerCount = AiUsageLedgerEntry::query()
            ->where('business_id', $business->id)
            ->where('processing_outcome', UsageProcessingOutcome::Recorded->value)
            ->where('source_message_id', $assistant->id)
            ->count();
        $this->assertSame(1, $ledgerCount);

        $this->assertSame(
            1,
            AiUsageLedgerEntry::query()->where('business_id', $business->id)->count(),
            'Tenant must have at most one ledger row for this recovery.'
        );

        $this->assertSame(
            $unrelatedBefore,
            Message::query()->whereHas('conversation', function ($q) use ($otherBusiness): void {
                $q->where('business_id', $otherBusiness->id);
            })->count(),
            'Concurrency fixture must not affect unrelated tenants.'
        );

        $this->assertSame('pgsql', DB::connection()->getDriverName());
    }

    private function assignPlan(Business $business): void
    {
        $plan = app(BillingPlanService::class)->createPlan([
            'code' => 'pg_wa_'.$business->slug,
            'name' => 'PG WA Plan',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => 50,
            'extra_unit_rate' => '1.00',
            'currency' => 'LKR',
        ]);
        app(BillingPlanService::class)->assignPlanToBusiness($business, $plan);
    }

    /**
     * @return array<string, mixed>
     */
    private function inboundPayload(string $wamid, string $text, string $phoneNumberId): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-pg',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '15550001111',
                            'phone_number_id' => $phoneNumberId,
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'Customer'],
                            'wa_id' => '94770001122',
                        ]],
                        'messages' => [[
                            'from' => '94770001122',
                            'id' => $wamid,
                            'timestamp' => (string) time(),
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ];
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
        $env['QUEUE_CONNECTION'] = 'sync';
        $env['CACHE_STORE'] = 'array';
        $env['AI_GATEWAY_SLEEP_ENABLED'] = '0';
        $env['AI_GATEWAY_MAX_RETRIES'] = '0';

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
