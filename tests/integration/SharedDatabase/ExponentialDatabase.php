<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use RuntimeException;

/**
 * Creates the database of a new Exponential 6 installation from the SQL files the Exponential kernel ships.
 */
final class ExponentialDatabase
{
    private const array FILES = [
        'sqlite' => ['sqlite/schema.sql', 'sqlite/cleandata.sql'],
        'mysql' => ['mysql/kernel_schema.sql', 'common/cleandata.sql'],
        // common/cleandata.sql has the backslash escapes of MySQL, the file for SQLite is standard SQL
        'postgresql' => ['postgresql/kernel_schema.sql', 'sqlite/cleandata.sql', 'postgresql/setval.sql'],
    ];

    private Connection $connection;

    private string $sqlDirectory;

    public function __construct(
        Connection $connection,
        string $exponentialDirectory
    ) {
        $this->connection = $connection;
        $this->sqlDirectory = $exponentialDirectory . '/kernel/sql/';
    }

    public function create(): void
    {
        $this->checkServer();
        $this->drop();
        foreach (self::FILES[$this->getEngine()] as $file) {
            $sql = file_get_contents($this->sqlDirectory . $file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read $this->sqlDirectory$file");
            }
            foreach ($this->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    /**
     * The sequences of Exponential belong to no table on PostgreSQL. Left behind, they take the names that the
     * sequences of the next test suite should get.
     */
    public function drop(): void
    {
        switch ($this->getEngine()) {
            case 'postgresql':
                $this->connection->executeStatement('DROP SCHEMA public CASCADE');
                $this->connection->executeStatement('CREATE SCHEMA public');

                return;
            case 'mysql':
                $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
                break;
            default:
                $this->connection->executeStatement('PRAGMA foreign_keys = OFF');
                $this->connection->executeStatement('PRAGMA synchronous = OFF');
        }

        foreach ($this->getTableNames() as $table) {
            // SQLite drops the tables of a full-text index with the index
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        if ($this->getEngine() === 'mysql') {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return array<string, int> the number of rows by table
     */
    public function countRows(): array
    {
        $rows = [];
        foreach ($this->getTableNames() as $table) {
            $rows[$table] = (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }
        ksort($rows);

        return $rows;
    }

    /**
     * A job that tests another database than its name says would be green and prove nothing.
     */
    private function checkServer(): void
    {
        $expected = (string)getenv('EXPECTED_DATABASE');
        if ($expected === '') {
            if ((string)getenv('CI') === '') {
                return;
            }
            throw new RuntimeException('Set EXPECTED_DATABASE to the database of the job, for example "MariaDB 11.4".');
        }

        $server = $this->getServer();
        if (!str_starts_with($server . '.', $expected . '.') && !str_starts_with($server, $expected . ' ')) {
            throw new RuntimeException("The job is for $expected, and the connection leads to $server.");
        }
        fwrite(STDERR, "The connection leads to $server.\n");
    }

    /**
     * What the server itself answers, not what the address of the connection says.
     */
    private function getServer(): string
    {
        $version = (string)$this->connection->fetchOne(match ($this->getEngine()) {
            'sqlite' => 'SELECT sqlite_version()',
            'postgresql' => 'SHOW server_version',
            default => 'SELECT VERSION()',
        });
        $name = match ($this->getEngine()) {
            'sqlite' => 'SQLite',
            'postgresql' => 'PostgreSQL',
            'mysql' => str_contains($version, 'MariaDB') ? 'MariaDB' : 'MySQL',
            default => $this->getEngine(),
        };

        return $name . ' ' . (preg_match('/^\d+(\.\d+)*/', $version, $matches) === 1 ? $matches[0] : $version);
    }

    private function getEngine(): string
    {
        return DatabaseCapabilitiesResolver::resolve($this->connection->getDatabasePlatform())->getName()->value;
    }

    /**
     * @return list<string> the names of the platform, as the connection translates them
     */
    private function getTableNames(): array
    {
        return array_values(array_map(
            static fn (OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(),
            $this->connection->createSchemaManager()->introspectTableNames()
        ));
    }

    /**
     * @return list<string>
     */
    private function split(string $sql): array
    {
        $sql = (string)preg_replace('/^--.*$/m', '', $sql);
        $string = $this->getEngine() === 'mysql' ? "'(?:[^'\\\\]++|\\\\.|'')*+'" : "'(?:[^']++|'')*+'";
        if (preg_match_all("/(?:[^;']++|$string)++/s", $sql, $matches) === false) {
            throw new RuntimeException('Cannot split the SQL file into statements');
        }

        return array_values(array_filter(array_map('trim', $matches[0])));
    }
}
