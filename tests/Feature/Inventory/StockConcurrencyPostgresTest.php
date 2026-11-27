<?php

namespace Tests\Feature\Inventory;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Concurrency verification against PostgreSQL (production engine).
 *
 * Opt-in: set RUN_POSTGRES_TESTS=1. Uses dedicated database sellora_testing
 * and never wipe/migrate the primary application database.
 */
#[Group('postgres')]
class StockConcurrencyPostgresTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_DATABASE = 'sellora_testing';

    /**
     * Concurrent worker processes must observe committed fixture rows.
     * An empty list disables RefreshDatabase transaction wrapping.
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
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL concurrency.');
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

    public function test_concurrent_receipts_do_not_lose_stock_updates(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $business = app(BusinessService::class)->create([
            'name' => 'Concurrency Shop',
            'slug' => 'concurrency-shop-'.uniqid(),
        ]);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'CONC-P-'.uniqid(),
            'name' => 'Concurrent Product',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'CONC-V-'.uniqid(),
            'name' => 'Default',
            'price' => '10.00',
            'is_available' => true,
        ]);

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 100,
            'reason' => 'Concurrency baseline',
            'idempotency_key' => 'conc-open-'.$variant->id,
        ]);

        $workers = 8;
        $processes = [];
        $workerEnv = $this->workerEnvironment();

        for ($i = 1; $i <= $workers; $i++) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/inventory_concurrency_worker.php'),
                (string) $business->id,
                (string) $variant->id,
                (string) $i,
            ], base_path(), $workerEnv);
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $failures = [];
        foreach ($processes as $index => $process) {
            $exitCode = $process->wait();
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
        $this->assertSame(100 + $workers, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(
            1 + $workers,
            DB::table('stock_movements')->where('product_variant_id', $variant->id)->count()
        );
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
