<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PDO;

/**
 * Shared bootstrap for feature tests when pdo_sqlite is unavailable.
 *
 * Uses dedicated database sellora_testing with credentials from the environment
 * or local .env (same pattern as existing *PostgresTest suites).
 */
trait ConfiguresSelloraPostgresTestingDatabase
{
    /** @var array<string, mixed> */
    private array $selloraPostgresOriginalEnv = [];

    private bool $selloraPostgresConfigured = false;

    protected function prepareSelloraTestingDatabase(): void
    {
        if (extension_loaded('pdo_sqlite')) {
            return;
        }

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Neither pdo_sqlite nor pdo_pgsql is available.');
        }

        if (! $this->configureSelloraPostgresTestingDatabase()) {
            $this->markTestSkipped('PostgreSQL sellora_testing database is not reachable.');
        }

        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
        $this->selloraPostgresConfigured = true;
    }

    protected function restoreSelloraTestingDatabaseEnv(): void
    {
        if (! $this->selloraPostgresConfigured) {
            return;
        }

        foreach ($this->selloraPostgresOriginalEnv as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);

                continue;
            }

            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
        $this->selloraPostgresConfigured = false;
    }

    private function configureSelloraPostgresTestingDatabase(): bool
    {
        $envFile = $this->readSelloraDotEnvCredentials();
        $host = (string) ($_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: ($envFile['DB_HOST'] ?? '127.0.0.1'));
        $port = (string) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: ($envFile['DB_PORT'] ?? '5432'));
        $user = (string) ($_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: ($envFile['DB_USERNAME'] ?? 'postgres'));
        $password = (string) ($_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: ($envFile['DB_PASSWORD'] ?? ''));
        $database = 'sellora_testing';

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
            return false;
        }

        $this->selloraPostgresOriginalEnv = [
            'DB_CONNECTION' => $_ENV['DB_CONNECTION'] ?? null,
            'DB_DATABASE' => $_ENV['DB_DATABASE'] ?? null,
            'DB_URL' => $_ENV['DB_URL'] ?? null,
            'DB_HOST' => $_ENV['DB_HOST'] ?? null,
            'DB_PORT' => $_ENV['DB_PORT'] ?? null,
            'DB_USERNAME' => $_ENV['DB_USERNAME'] ?? null,
            'DB_PASSWORD' => $_ENV['DB_PASSWORD'] ?? null,
        ];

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

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function readSelloraDotEnvCredentials(): array
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'.env';
        if (! is_file($path)) {
            return [];
        }

        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (! str_contains($line, '=') || str_starts_with(trim($line), '#')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value, " \t\"'");
        }

        return $values;
    }
}
