<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    /** Server databases tests may migrate, truncate or write to. */
    private const ISOLATED_TEST_DATABASES = ['sellora_phpunit', 'sellora_testing'];

    /**
     * Prefer sqlite in-memory when available. On hosts without pdo_sqlite
     * (common on some Windows PHP builds), fall back to a dedicated PostgreSQL
     * test database before the application boots.
     *
     * An explicitly selected PostgreSQL test database (the *PostgresTest suites,
     * or DB_CONNECTION=pgsql + DB_DATABASE=sellora_testing) is kept: those suites
     * spawn worker processes against it, so the test process must use it too.
     */
    protected function setUp(): void
    {
        if (! extension_loaded('pdo_sqlite') && extension_loaded('pdo_pgsql')
            && ! $this->usesExplicitPostgresTestDatabase()) {
            $this->configurePostgresFallbackDatabase();
        }

        parent::setUp();
    }

    /**
     * Refuses to boot against anything but an isolated test database, before
     * RefreshDatabase can migrate or write.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = (string) $app['config']->get('database.default');
        $driver = (string) $app['config']->get("database.connections.{$connection}.driver");
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if ($driver !== 'sqlite' && ! in_array($database, self::ISOLATED_TEST_DATABASES, true)) {
            throw new \RuntimeException(sprintf(
                'Refusing to run tests against %s database "%s"; use one of: %s.',
                $driver,
                $database,
                implode(', ', self::ISOLATED_TEST_DATABASES),
            ));
        }

        return $app;
    }

    private function usesExplicitPostgresTestDatabase(): bool
    {
        return getenv('DB_CONNECTION') === 'pgsql'
            && in_array((string) getenv('DB_DATABASE'), self::ISOLATED_TEST_DATABASES, true);
    }

    private function configurePostgresFallbackDatabase(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }

        $envFile = [];
        $path = dirname(__DIR__).DIRECTORY_SEPARATOR.'.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (str_starts_with(trim($line), '#') || ! str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $envFile[trim($k)] = trim($v, " \t\"'");
            }
        }

        $host = (string) ($envFile['DB_HOST'] ?? '127.0.0.1');
        $port = (string) ($envFile['DB_PORT'] ?? '5432');
        $user = (string) ($envFile['DB_USERNAME'] ?? 'postgres');
        $password = (string) ($envFile['DB_PASSWORD'] ?? '');
        $database = 'sellora_phpunit';

        try {
            $pdo = new PDO(
                sprintf('pgsql:host=%s;port=%s;dbname=postgres', $host, $port),
                $user,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $exists = $pdo->query("SELECT 1 FROM pg_database WHERE datname = '{$database}'")->fetchColumn();
            if (! $exists) {
                $pdo->exec('CREATE DATABASE '.$database);
            }
        } catch (\Throwable) {
            return;
        }

        foreach ([
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => $database,
            'DB_URL' => '',
            'DB_HOST' => $host,
            'DB_PORT' => $port,
            'DB_USERNAME' => $user,
            'DB_PASSWORD' => $password,
        ] as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $ready = true;
    }
}
