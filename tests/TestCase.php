<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    /**
     * Prefer sqlite in-memory when available. On hosts without pdo_sqlite
     * (common on some Windows PHP builds), fall back to a dedicated PostgreSQL
     * test database before the application boots.
     */
    protected function setUp(): void
    {
        if (! extension_loaded('pdo_sqlite') && extension_loaded('pdo_pgsql')) {
            $this->configurePostgresFallbackDatabase();
        }

        parent::setUp();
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
