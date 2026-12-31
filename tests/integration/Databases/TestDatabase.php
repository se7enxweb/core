<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\DoctrineSchema\Database\Oracle\OracleMiddleware;
use Ibexa\DoctrineSchema\Database\SqlServer\SqlServerMiddleware;
use RuntimeException;

/**
 * A database of its own on one of the servers in the environment variable TEST_DATABASES, which holds one line for
 * each: the name, a space, and the address of an administrator without the name of a database. On Oracle the address has
 * the service, and a database is a user.
 *
 * Everything in the databases "exponential_test_..." is lost.
 */
final readonly class TestDatabase
{
    private const array DRIVERS = ['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite', 'sqlsrv' => 'sqlsrv', 'oci8' => 'oci8'];

    private const string ORACLE_PASSWORD = 'test';

    /** The errors of Oracle for a user that does not exist, and for one that is still connected */
    private const int ORACLE_NO_USER = 1918;
    private const int ORACLE_USER_IS_CONNECTED = 1940;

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

    /**
     * The databases to test, when the others are only there to copy from and to.
     *
     * @return list<string>
     */
    public static function getTestedEngines(): array
    {
        $engine = (string)getenv('TESTED_DATABASE');

        return $engine === '' ? self::getEngines() : [$engine];
    }

    public static function create(
        string $engine,
        string $purpose
    ): self {
        $database = self::get($engine, $purpose);
        $database->drop();
        if ($database->isOracle()) {
            $connection = self::connectToServer($engine);
            $password = self::ORACLE_PASSWORD;
            $connection->executeStatement(
                "CREATE USER $database->name IDENTIFIED BY $password DEFAULT TABLESPACE USERS QUOTA UNLIMITED ON USERS"
            );
            $connection->executeStatement("GRANT CREATE SESSION, CREATE TABLE, CREATE SEQUENCE TO $database->name");
            $connection->close();
            $database->checkName();
        } elseif (!$database->isSqlite()) {
            $connection = self::connectToServer($engine);
            $connection->executeStatement(match (self::getScheme($engine)) {
                'mysql' => "CREATE DATABASE $database->name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci",
                'sqlsrv' => "CREATE DATABASE $database->name",
                default => "CREATE DATABASE $database->name ENCODING 'UTF8' TEMPLATE template0",
            });
            if ($database->isSqlServer()) {
                $connection->executeStatement("ALTER DATABASE $database->name SET READ_COMMITTED_SNAPSHOT ON");
                $connection->executeStatement("ALTER DATABASE $database->name SET ALLOW_SNAPSHOT_ISOLATION ON");
            }
            $connection->close();
            $database->checkName();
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
        if (self::getScheme($engine) === 'oci8') {
            $url = (new self($engine, $name, $server))->withUser($name, self::ORACLE_PASSWORD);

            return new self($engine, $name, $url);
        }
        [$address, $query] = explode('?', $server, 2) + ['', ''];

        return new self($engine, $name, rtrim($address, '/') . "/$name" . ($query === '' ? '' : '?' . $query));
    }

    /**
     * What the server itself answers: a test in another database than its own would prove nothing.
     */
    private function checkName(): void
    {
        $connection = $this->connect();
        $name = $connection->fetchOne(match (self::getScheme($this->engine)) {
            'sqlsrv' => 'SELECT DB_NAME()',
            'pgsql' => 'SELECT current_database()',
            'oci8' => 'SELECT LOWER(USER) FROM DUAL',
            default => 'SELECT DATABASE()',
        });
        $connection->close();
        if ($name !== $this->name) {
            throw new RuntimeException("The connection leads to another database than $this->name.");
        }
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
        if ($this->isOracle()) {
            self::dropOracleUser($connection, $this->name);
            $connection->close();

            return;
        }
        if ($this->isSqlServer()) {
            $connection->executeStatement(
                "IF DB_ID('$this->name') IS NOT NULL ALTER DATABASE $this->name SET SINGLE_USER WITH ROLLBACK IMMEDIATE"
            );
        }
        $connection->executeStatement(
            "DROP DATABASE IF EXISTS $this->name" . (self::getScheme($this->engine) === 'pgsql' ? ' WITH (FORCE)' : '')
        );
        $connection->close();
    }

    /**
     * Oracle keeps a user that is still connected, and ends a session some time after it is told to.
     */
    public static function dropOracleUser(
        Connection $administrator,
        string $user
    ): void {
        $administrator->executeStatement(sprintf(
            <<<'SQL'
                BEGIN
                    FOR s IN (SELECT SID, SERIAL# AS SERIAL FROM V$SESSION WHERE USERNAME = '%s') LOOP
                        BEGIN
                            EXECUTE IMMEDIATE 'ALTER SYSTEM KILL SESSION ''' || s.SID || ',' || s.SERIAL || ''' IMMEDIATE';
                        EXCEPTION WHEN OTHERS THEN NULL;
                        END;
                    END LOOP;
                END;
                SQL,
            strtoupper($user)
        ));
        for ($attempt = 1; ; ++$attempt) {
            try {
                $administrator->executeStatement("DROP USER $user CASCADE");

                return;
            } catch (DriverException $e) {
                if ($e->getCode() === self::ORACLE_NO_USER) {
                    return;
                }
                if ($e->getCode() !== self::ORACLE_USER_IS_CONNECTED || $attempt === 50) {
                    throw $e;
                }
                usleep(200000);
            }
        }
    }

    public function connect(): Connection
    {
        return self::open((new DsnParser(self::DRIVERS))->parse($this->url));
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

    /**
     * Whether two texts are the same for a unique index, with the collation of {@see create()}: "case" for "a" and "A",
     * "blanks" for "a" and "a ", "accents" for "a" and "á".
     */
    public function ignores(string $difference): bool
    {
        return match (self::getScheme($this->engine)) {
            'mysql' => true,
            'sqlsrv' => $difference !== 'accents',
            default => false,
        };
    }

    /**
     * An empty text is NULL there.
     */
    public function isOracle(): bool
    {
        return self::getScheme($this->engine) === 'oci8';
    }

    /**
     * True for MariaDB as well.
     */
    public function isMySql(): bool
    {
        return self::getScheme($this->engine) === 'mysql';
    }

    public function isPostgreSql(): bool
    {
        return self::getScheme($this->engine) === 'pgsql';
    }

    public function isSqlServer(): bool
    {
        return self::getScheme($this->engine) === 'sqlsrv';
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
        } elseif (self::getScheme($engine) === 'sqlsrv') {
            // The address gives an empty name, which SQL Server looks for
            $params['dbname'] = 'master';
        }

        return self::open($params);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function open(array $params): Connection
    {
        $configuration = new Configuration();
        if ($params['driver'] === 'sqlsrv') {
            $configuration->setMiddlewares([new SqlServerMiddleware()]);
        } elseif ($params['driver'] === 'oci8') {
            $configuration->setMiddlewares([new OracleMiddleware()]);
        }

        return DriverManager::getConnection($params, $configuration);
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
