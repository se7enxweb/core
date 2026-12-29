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

    /** Tables by the statement that changes them. */
    private const array COLLATIONS = [
        'mysql' => [
            'ALTER TABLE %s CONVERT TO CHARACTER SET latin1 COLLATE latin1_swedish_ci' => ['ezsection', 'ezcobj_state'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET latin1 COLLATE latin1_german1_ci' => ['ezcobj_state_group'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8 COLLATE utf8_general_ci' => ['ezrole', 'ezpolicy_limitation'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8 COLLATE utf8_unicode_ci' => ['ezcobj_state_language'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' => ['ezcontentobject_tree'],
            'ALTER TABLE %s CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' => ['ezcontent_language', 'ezpolicy'],
        ],
        'postgresql' => [
            'ALTER TABLE %s ALTER COLUMN name TYPE VARCHAR(255) COLLATE "C"' => ['ezsection'],
            'ALTER TABLE %s ALTER COLUMN name TYPE VARCHAR(255) COLLATE "POSIX"' => ['ezrole'],
        ],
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
        $this->dropEverything();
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
     * Gives the tables different character sets and collations, as in databases that were upgraded over the years.
     */
    public function mixCollations(): void
    {
        foreach (self::COLLATIONS[$this->getEngine()] ?? [] as $statement => $tables) {
            foreach ($tables as $table) {
                $this->connection->executeStatement(sprintf($statement, $table));
            }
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

    private function dropEverything(): void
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
