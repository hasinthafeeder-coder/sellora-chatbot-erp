<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\OAuthStateService;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthState;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Opt-in PostgreSQL concurrency checks for Meta OAuth state + connection races.
 *
 * Skipped unless RUN_POSTGRES_TESTS=1 and sellora_testing is reachable.
 * Never calls real Meta APIs — workers exercise domain services only.
 */
#[Group('postgres')]
class MetaAccountConnectionPostgresTest extends TestCase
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
            $this->markTestSkipped('Set RUN_POSTGRES_TESTS=1 to verify PostgreSQL Meta OAuth concurrency.');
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

    public function test_concurrent_oauth_state_consume_accepts_exactly_once(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'OAuth State Conc',
            'slug' => 'oauth-state-conc-'.uniqid(),
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        $state = app(OAuthStateService::class)->issue(
            $business,
            $user,
            PlatformIdentifier::FacebookMessenger
        );

        $workers = 8;
        $results = $this->runWorkers($workers, function (int $i) use ($state): array {
            return [
                PHP_BINARY,
                base_path('tests/Support/meta_oauth_concurrency_worker.php'),
                'consume-state',
                $state->state,
                PlatformIdentifier::FacebookMessenger->value,
                (string) $i,
            ];
        });

        $accepted = count(array_filter($results, fn (array $r): bool => $r['exit'] === 0));
        $rejected = count(array_filter($results, fn (array $r): bool => $r['exit'] === 2));

        $this->assertSame(1, $accepted, 'Exactly one worker must consume the OAuth state.');
        $this->assertSame($workers - 1, $rejected, 'All other workers must be rejected as replay.');
        $this->assertNotNull(PlatformOAuthState::query()->whereKey($state->id)->value('consumed_at'));
    }

    public function test_competing_reconnects_cannot_overwrite_working_connection(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $business = app(BusinessService::class)->create([
            'name' => 'Reconnect Conc',
            'slug' => 'reconnect-conc-'.uniqid(),
        ]);

        $existing = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-keep',
            'display_name' => 'Keep Page',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'keep-token', 'access_token' => 'keep-token'],
            'outbound_enabled' => true,
        ]);

        $workers = 6;
        $results = $this->runWorkers($workers, function (int $i) use ($business): array {
            return [
                PHP_BINARY,
                base_path('tests/Support/meta_oauth_concurrency_worker.php'),
                'upsert-connection',
                (string) $business->id,
                PlatformIdentifier::FacebookMessenger->value,
                'page-other-'.$i,
                'attacker-token-'.$i,
                (string) $i,
            ];
        });

        $accepted = count(array_filter($results, fn (array $r): bool => $r['exit'] === 0));
        $rejected = count(array_filter($results, fn (array $r): bool => $r['exit'] === 2));

        $this->assertSame(0, $accepted, 'No competing different-account reconnect may succeed.');
        $this->assertSame($workers, $rejected);

        $existing->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $existing->status);
        $this->assertSame('page-keep', $existing->external_account_id);
        $this->assertSame('keep-token', $existing->credentials['page_access_token'] ?? null);
        $this->assertSame(
            1,
            PlatformConnection::query()
                ->where('business_id', $business->id)
                ->whereNull('disconnected_at')
                ->where('status', '!=', PlatformConnectionStatus::Disconnected->value)
                ->count()
        );
    }

    public function test_cross_tenant_cannot_claim_same_active_external_account(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $businessA = app(BusinessService::class)->create([
            'name' => 'Tenant A Conc',
            'slug' => 'tenant-a-conc-'.uniqid(),
        ]);
        $businessB = app(BusinessService::class)->create([
            'name' => 'Tenant B Conc',
            'slug' => 'tenant-b-conc-'.uniqid(),
        ]);

        $sharedExternal = 'page-shared-'.uniqid();

        $workers = 8;
        $results = $this->runWorkers($workers, function (int $i) use ($businessA, $businessB, $sharedExternal): array {
            $businessId = ($i % 2 === 0) ? $businessA->id : $businessB->id;

            return [
                PHP_BINARY,
                base_path('tests/Support/meta_oauth_concurrency_worker.php'),
                'claim-external',
                (string) $businessId,
                PlatformIdentifier::FacebookMessenger->value,
                $sharedExternal,
                'claim-token-'.$i,
                (string) $i,
            ];
        });

        $accepted = array_values(array_filter($results, fn (array $r): bool => $r['exit'] === 0));
        $rejected = array_values(array_filter($results, fn (array $r): bool => $r['exit'] === 2));

        $this->assertNotEmpty($accepted, 'At least one worker must bind the external account.');
        $this->assertNotEmpty($rejected, 'The losing tenant workers must be rejected.');

        // Same-tenant concurrent refreshes of the same external account may all
        // succeed; distinct businesses must not.
        $acceptedBusinessIds = [];
        foreach ($accepted as $row) {
            if (preg_match('/business=(\d+)/', $row['out'], $matches) === 1) {
                $acceptedBusinessIds[] = (int) $matches[1];
            }
        }
        $this->assertNotEmpty($acceptedBusinessIds);
        $this->assertCount(1, array_unique($acceptedBusinessIds), 'Only one tenant may own the active external account.');

        $owners = PlatformConnection::query()
            ->where('platform', PlatformIdentifier::FacebookMessenger->value)
            ->where('external_account_id', $sharedExternal)
            ->whereNull('disconnected_at')
            ->where('status', '!=', PlatformConnectionStatus::Disconnected->value)
            ->pluck('business_id')
            ->unique()
            ->values()
            ->all();

        $this->assertCount(1, $owners);
        $this->assertSame($acceptedBusinessIds[0], $owners[0]);
    }

    public function test_whatsapp_connection_unchanged_after_conflicting_concurrent_reconnects(): void
    {
        if (! $this->postgresReady) {
            $this->markTestSkipped('PostgreSQL test database is not available.');
        }

        $business = app(BusinessService::class)->create([
            'name' => 'WA Conc Shop',
            'slug' => 'wa-conc-'.uniqid(),
        ]);

        $existing = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-keep',
            'display_name' => 'Existing WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'wa-keep-token',
                'phone_number_id' => 'phone-keep',
            ],
            'outbound_enabled' => true,
            'webhook_subscribed' => true,
        ]);

        $workers = 6;
        $results = $this->runWorkers($workers, function (int $i) use ($business): array {
            return [
                PHP_BINARY,
                base_path('tests/Support/meta_oauth_concurrency_worker.php'),
                'upsert-connection',
                (string) $business->id,
                PlatformIdentifier::WhatsappBusiness->value,
                'phone-other-'.$i,
                'wa-attacker-'.$i,
                (string) $i,
            ];
        });

        $accepted = count(array_filter($results, fn (array $r): bool => $r['exit'] === 0));
        $this->assertSame(0, $accepted);

        $existing->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $existing->status);
        $this->assertSame('phone-keep', $existing->external_account_id);
        $this->assertSame('wa-keep-token', $existing->credentials['access_token'] ?? null);
        $this->assertTrue((bool) $existing->outbound_enabled);
        $this->assertTrue((bool) $existing->webhook_subscribed);
        $this->assertSame(
            1,
            PlatformConnection::query()->where('business_id', $business->id)->count()
        );
    }

    /**
     * @param  callable(int): list<string>  $argvBuilder
     * @return list<array{exit: int, out: string, err: string}>
     */
    private function runWorkers(int $workers, callable $argvBuilder): array
    {
        $workerEnv = $this->workerEnvironment();
        $processes = [];

        for ($i = 1; $i <= $workers; $i++) {
            $process = new Process($argvBuilder($i), base_path(), $workerEnv);
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        foreach ($processes as $process) {
            $exit = $process->wait();
            $results[] = [
                'exit' => $exit,
                'out' => trim($process->getOutput()),
                'err' => trim($process->getErrorOutput()),
            ];
        }

        $unexpected = array_filter($results, fn (array $r): bool => ! in_array($r['exit'], [0, 2], true));
        $this->assertSame(
            [],
            array_map(
                fn (array $r): string => 'exit='.$r['exit'].' out='.$r['out'].' err='.$r['err'],
                array_values($unexpected)
            ),
            'Workers must exit 0 (accepted) or 2 (rejected), not crash.'
        );

        return $results;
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
