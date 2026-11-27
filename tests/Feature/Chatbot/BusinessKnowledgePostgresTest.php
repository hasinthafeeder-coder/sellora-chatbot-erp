<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Chatbot\Services\SalesContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL verification for business knowledge + sales context.
 *
 * RUN_POSTGRES_TESTS=1 vendor/bin/phpunit --filter=BusinessKnowledgePostgresTest
 */
#[Group('postgres')]
class BusinessKnowledgePostgresTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_DATABASE = 'sellora_testing';

    /** @var array<string, mixed> */
    private array $originalEnv = [];

    private bool $postgresReady = false;

    protected function setUp(): void
    {
        if (getenv('RUN_POSTGRES_TESTS') !== '1') {
            parent::setUp();
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL business knowledge.');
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

    public function test_business_knowledge_json_and_decimal_work_on_postgresql(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertTrue(Schema::hasTable('business_knowledge'));

        $business = app(BusinessService::class)->create([
            'name' => 'PG Knowledge Shop',
            'slug' => 'pg-knowledge-shop',
        ]);

        $knowledge = app(BusinessKnowledgeService::class)->upsert($business, [
            'description' => 'PG description',
            'delivery_fee_amount' => '125.50',
            'cod_available' => true,
            'faqs' => [
                ['question' => 'PG Q?', 'answer' => 'PG A'],
            ],
        ]);

        $this->assertSame('125.50', $knowledge->fresh()->delivery_fee_amount);
        $this->assertIsArray($knowledge->fresh()->faqs);

        $context = app(SalesContextService::class)->buildForBusiness($business);
        $this->assertSame('PG description', $context->knowledge['description']);
        $this->assertSame('125.50', $context->knowledge['delivery_fee_amount']);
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
