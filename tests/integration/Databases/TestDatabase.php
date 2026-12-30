<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use RuntimeException;

/**
 * A database of its own on one of the servers in the environment variable TEST_DATABASES, which holds one line for
 * each: the name, a space, and the address of an administrator without the name of a database.
 *
 * Everything in the databases "exponential_test_..." is lost.
 */
final readonly class TestDatabase
{
    private const array DRIVERS = ['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite'];

    private function __construct(
        public string $engine,
        public string $name,
        public string $url
    ) {}

    /**
     * @return list<string>
     */
    public static function getEngines(): array
    {
        return array_keys(self::getServers());
    }

    public static function create(
        string $engine,
        string $purpose
    ): self {
        $database = self::get($engine, $purpose);
        $database->drop();
        if (!$database->isSqlite()) {
            $connection = self::connectToServer($engine);
            $connection->executeStatement(match (self::getScheme($engine)) {
                'mysql' => "CREATE DATABASE $database->name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci",
                default => "CREATE DATABASE $database->name ENCODING 'UTF8' TEMPLATE template0",
            });
            $connection->close();
        }

        return $database;
    }

    /**
     * The address, without creating anything.
     */
    public static function get(
        string $engine,
        string $purpose
    ): self {
        $name = 'exponential_test_' . $purpose;
        $server = self::getServers()[$engine] ?? throw new RuntimeException("TEST_DATABASES has no $engine.");
        if (self::getScheme($engine) === 'sqlite') {
            return new self($engine, $name, 'sqlite:///' . sys_get_temp_dir() . "/$name.db");
        }
        [$address, $query] = explode('?', $server, 2) + ['', ''];

        return new self($engine, $name, rtrim($address, '/') . "/$name" . ($query === '' ? '' : '?' . $query));
    }

    public function drop(): void
    {
        if ($this->isSqlite()) {
            foreach (['', '-wal', '-shm', '.writer-lock', '.writer-queue'] as $suffix) {
                if (is_file($this->getFile() . $suffix)) {
                    unlink($this->getFile() . $suffix);
                }
            }

            return;
        }

        $connection = self::connectToServer($this->engine);
        $connection->executeStatement(
            "DROP DATABASE IF EXISTS $this->name" . (self::getScheme($this->engine) === 'pgsql' ? ' WITH (FORCE)' : '')
        );
        $connection->close();
    }

    public function connect(): Connection
    {
        return DriverManager::getConnection((new DsnParser(self::DRIVERS))->parse($this->url));
    }

    public function connectAsAdministrator(): Connection
    {
        return self::connectToServer($this->engine);
    }

    public function withUser(
        string $user,
        string $password
    ): string {
        return (string)preg_replace('~//[^@/]*@~', '//' . $user . ':' . rawurlencode($password) . '@', $this->url);
    }

    public function isSqlite(): bool
    {
        return self::getScheme($this->engine) === 'sqlite';
    }

    public function isPostgreSql(): bool
    {
        return self::getScheme($this->engine) === 'pgsql';
    }

    public function getFile(): string
    {
        return substr($this->url, strlen('sqlite:///'));
    }

    private static function connectToServer(string $engine): Connection
    {
        $params = (new DsnParser(self::DRIVERS))->parse(self::getServers()[$engine]);
        if (self::getScheme($engine) === 'pgsql') {
            // PostgreSQL has no connection without a database
            $params['dbname'] = 'postgres';
        }

        return DriverManager::getConnection($params);
    }

    private static function getScheme(string $engine): string
    {
        return (string)strstr(self::getServers()[$engine] ?? '', ':', true);
    }

    /**
     * @return array<string, string> address by name
     */
    private static function getServers(): array
    {
        $servers = [];
        foreach (preg_split('/\R/', trim((string)getenv('TEST_DATABASES')), -1, PREG_SPLIT_NO_EMPTY) ?: ['SQLite sqlite:'] as $line) {
            [$name, $url] = explode(' ', trim($line), 2);
            $servers[$name] = $url;
        }

        return $servers;
    }
}
