<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Fulfilment\Models\FulfilmentBatch;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL concurrency checks for Task 32 fulfilment (Decision 7).
 *
 * Skipped unless RUN_POSTGRES_TESTS=1 and sellora_testing is reachable.
 * Sequential SQLite fulfilment tests must not be treated as concurrency proof.
 */
#[Group('postgres')]
class OrderFulfilmentPostgresTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_DATABASE = 'sellora_testing';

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
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL fulfilment concurrency.');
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

    public function test_concurrent_fulfil_without_idempotency_key_cannot_over_issue_stock(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Fulfil Conc Shop',
            'slug' => 'fulfil-conc-'.uniqid(),
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'FUL-CONC-P-'.uniqid(),
            'name' => 'Fulfil Conc Product',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'FUL-CONC-V-'.uniqid(),
            'name' => 'Default',
            'price' => '25.00',
            'cost_price' => '1.00',
            'is_available' => true,
        ]);

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'fulfil-conc-open-'.$variant->id,
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'fulfil-conc-order-'.$variant->id,
        ]);
        $order = app(OrderService::class)->confirm($business, $order, $user)->load('items');
        $item = $order->items->firstOrFail();

        $this->assertSame(5, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(0, (int) $item->fulfilled_quantity);

        $workers = 8;
        $processes = [];
        $workerEnv = $this->workerEnvironment();

        for ($i = 1; $i <= $workers; $i++) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/fulfilment_concurrency_worker.php'),
                (string) $business->id,
                (string) $order->id,
                (string) $item->id,
                (string) $user->id,
                (string) $i,
                '1',
            ], base_path(), $workerEnv);
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $failures = [];
        $successes = 0;
        $rejections = 0;

        foreach ($processes as $index => $process) {
            $exitCode = $process->wait();
            $output = trim($process->getOutput());

            if ($exitCode !== 0) {
                $failures[] = sprintf(
                    'worker %d exit=%d out=%s err=%s',
                    $index + 1,
                    $exitCode,
                    $output,
                    trim($process->getErrorOutput())
                );

                continue;
            }

            if (str_starts_with($output, 'ok ')) {
                $successes++;
            } elseif (str_starts_with($output, 'rejected ')) {
                $rejections++;
            } else {
                $failures[] = sprintf('worker %d unexpected output: %s', $index + 1, $output);
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertSame(1, $successes, 'Exactly one concurrent fulfil must succeed.');
        $this->assertSame($workers - 1, $rejections, 'All other concurrent fulfils must be rejected.');

        $order = $order->fresh(['items']);
        $this->assertSame(1, (int) $order->items->first()->fulfilled_quantity);
        $this->assertTrue($order->isFullyFulfilled());
        $this->assertSame(4, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(1, FulfilmentBatch::query()->where('order_id', $order->id)->count());
        $this->assertSame(
            1,
            StockMovement::query()
                ->where('product_variant_id', $variant->id)
                ->where('movement_type', StockMovementType::Issue->value)
                ->count()
        );
        $this->assertSame(
            1,
            (int) DB::table('fulfilment_batch_lines')->where('order_item_id', $item->id)->sum('quantity')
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
