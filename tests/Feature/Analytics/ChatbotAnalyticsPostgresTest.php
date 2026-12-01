<?php

namespace Tests\Feature\Analytics;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Enums\AiTokenUsageSource;
use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\Analytics\Services\PlatformChatbotAnalyticsService;
use App\Domain\Analytics\Services\TenantChatbotAnalyticsService;
use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL verification for chatbot analytics aggregates.
 *
 * Set RUN_POSTGRES_TESTS=1. Uses dedicated database sellora_testing.
 *
 * Example:
 *   RUN_POSTGRES_TESTS=1 vendor/bin/phpunit --filter=ChatbotAnalyticsPostgresTest
 *
 * @group postgres
 */
#[Group('postgres')]
class ChatbotAnalyticsPostgresTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_DATABASE = 'sellora_testing';

    private const TEST_ROLE = 'member';

    /** @var array<string, mixed> */
    private array $originalEnv = [];

    private bool $postgresReady = false;

    protected function setUp(): void
    {
        if (getenv('RUN_POSTGRES_TESTS') !== '1') {
            parent::setUp();
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL chatbot analytics.');
        }

        if (! $this->configurePostgresTestingDatabase()) {
            parent::setUp();
            $this->markTestSkipped('PostgreSQL sellora_testing database is not reachable.');
        }

        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];

        parent::setUp();
        $this->postgresReady = true;
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->postgresReady) {
            $this->restoreEnv();
            RefreshDatabaseState::$migrated = false;
            RefreshDatabaseState::$inMemoryConnections = [];
        }
    }

    public function test_postgres_json_metadata_filters_and_indexes_support_analytics(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertTrue(Schema::hasTable('conversations'));
        $this->assertTrue(Schema::hasTable('messages'));
        $this->assertTrue(Schema::hasTable('conversation_events'));
        $this->assertTrue(Schema::hasTable('platform_webhook_events'));
        $this->assertTrue(Schema::hasTable('ai_request_events'));

        $business = app(BusinessService::class)->create([
            'name' => 'Pg Analytics',
            'slug' => 'pg-analytics',
        ]);
        $user = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $now = CarbonImmutable::now('Asia/Colombo');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling->value,
            'needs_human' => false,
        ]);
        Conversation::query()->whereKey($conversation->id)->update([
            'created_at' => $now->subDay()->utc(),
            'updated_at' => $now->subDay()->utc(),
        ]);

        $assistant = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'ok',
            'metadata' => ['outcome' => 'success'],
        ]);
        Message::query()->whereKey($assistant->id)->update([
            'created_at' => $now->subHours(2)->utc(),
            'updated_at' => $now->subHours(2)->utc(),
        ]);
        $customer = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'fail path',
            'metadata' => ['ai_error' => true],
        ]);
        Message::query()->whereKey($customer->id)->update([
            'created_at' => $now->subHour()->utc(),
            'updated_at' => $now->subHour()->utc(),
        ]);

        AiRequestEvent::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'request_id' => 'pg-req-1',
            'outcome' => AiRequestOutcome::Success->value,
            'provider' => 'gemini',
            'model' => 'gemini-test',
            'attempt_count' => 2,
            'duration_ms' => 50,
            'token_usage_source' => AiTokenUsageSource::ProviderReported->value,
            'input_tokens' => 5,
            'output_tokens' => 3,
            'total_tokens' => 8,
            'created_at' => $now->subHour()->utc(),
        ]);
        AiRequestEvent::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'request_id' => 'pg-req-2',
            'outcome' => AiRequestOutcome::Timeout->value,
            'provider' => 'gemini',
            'model' => 'gemini-test',
            'attempt_count' => 3,
            'duration_ms' => 90,
            'token_usage_source' => AiTokenUsageSource::Unavailable->value,
            'created_at' => $now->subHour()->utc(),
        ]);

        $tenant = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $tenant['period']['successful_ai_replies']);
        $this->assertSame(1, $tenant['period']['ai_processing_failures']);
        $this->assertSame(1, $tenant['period']['customer_inbound_messages']);
        $this->assertSame(2, $tenant['ai_reliability']['attempts']);
        $this->assertSame(1, $tenant['ai_reliability']['successful_requests']);
        $this->assertSame(1, $tenant['ai_reliability']['failed_requests']);
        $this->assertSame(1, $tenant['ai_reliability']['failures_by_category']['timeout']);
        $this->assertSame(3, $tenant['ai_reliability']['retry_extra_attempts']);
        $this->assertSame(8, $tenant['ai_reliability']['provider_token_usage']['total_tokens']);

        $platform = app(PlatformChatbotAnalyticsService::class)->dashboard(
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            20,
            $now,
        );

        $this->assertGreaterThanOrEqual(1, $platform['totals']['total_businesses']);
        $this->assertGreaterThanOrEqual(1, $platform['totals']['successful_ai_replies']);
        $this->assertGreaterThanOrEqual(2, $platform['ai_reliability']['attempts']);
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

    private function restoreEnv(): void
    {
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
            if (! str_contains($line, '=') || str_starts_with(trim($line), '#')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value);
        }

        return $values;
    }
}
