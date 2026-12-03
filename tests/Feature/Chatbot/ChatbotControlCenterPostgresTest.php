<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL verification for Chatbot Control Center schema and queries.
 *
 * Set RUN_POSTGRES_TESTS=1 and run this class in isolation (same convention as
 * StockConcurrencyPostgresTest). Uses dedicated database sellora_testing and
 * never targets the primary application database.
 *
 * Example:
 *   RUN_POSTGRES_TESTS=1 vendor/bin/phpunit --filter=ChatbotControlCenterPostgresTest
 */
#[Group('postgres')]
class ChatbotControlCenterPostgresTest extends TestCase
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
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL chatbot schema.');
        }

        if (! $this->configurePostgresTestingDatabase()) {
            parent::setUp();
            $this->markTestSkipped('PostgreSQL sellora_testing database is not reachable.');
        }

        // Switching drivers mid-suite requires a fresh migration state.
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

    public function test_chatbot_schema_and_queries_work_on_postgresql(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertTrue(Schema::hasTable('chatbot_settings'));
        $this->assertTrue(Schema::hasTable('platform_connections'));

        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'PG Chat Shop',
            'slug' => 'pg-chat-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $other = app(BusinessService::class)->create([
            'name' => 'PG Other Shop',
            'slug' => 'pg-other-shop',
        ]);

        $connections = app(PlatformConnectionService::class);
        $own = $connections->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'pg-wa-1',
            'display_name' => 'PG WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'pg-secret-token',
            'last_checked_at' => now(),
        ]);
        $connections->recordConnection($other, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'pg-wa-other',
            'display_name' => 'Other WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'other-secret',
            'last_checked_at' => now(),
        ]);

        $overview = app(ChatbotControlCenterService::class)->overviewForBusiness($business);

        $this->assertSame('not_configured', $overview['chatbot_status']);
        $this->assertTrue($overview['billing']['available']);
        $this->assertFalse($overview['billing']['configured']);
        $this->assertNull($overview['billing']['plan']);

        $labels = collect($overview['platforms'])
            ->flatMap(fn (array $platform) => collect($platform['connections'])->pluck('display_name'))
            ->all();

        $this->assertContains('PG WA', $labels);
        $this->assertNotContains('Other WA', $labels);

        $serialized = $own->fresh()->toJson();
        $this->assertStringNotContainsString('pg-secret-token', $serialized);

        DB::transaction(function () use ($connections, $own, $business): void {
            $connections->disconnect($own, $business, confirmed: true);
        });

        $this->assertSame(PlatformConnectionStatus::Disconnected, $own->fresh()->status);
        $this->assertNull(DB::table('platform_connections')->where('id', $own->id)->value('credentials'));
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
