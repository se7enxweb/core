<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\Test\Persistence\Fixture;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Schema\Column;
use Ibexa\Contracts\Core\Test\Persistence\AppendOnlyFixture;
use Ibexa\Contracts\Core\Test\Persistence\Fixture;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Core\Repository\MongoDbImporter;

/**
 * Database fixture importer.
 *
 * @internal for internal use by Repository test setup
 */
final class FixtureImporter
{
    private Connection $connection;

    /** @var array<string, string|null> */
    private static array $resetSequenceStatements = [];

    /** @var (Closure(): MongoDbImporter)|null */
    private ?Closure $mongoDbImporter;

    /**
     * @param (Closure(): MongoDbImporter)|null $mongoDbImporter used when the connection is one to MongoDB
     */
    public function __construct(
        Connection $connection,
        ?Closure $mongoDbImporter = null
    ) {
        $this->connection = $connection;
        $this->mongoDbImporter = $mongoDbImporter;
    }

    /**
     * @throws Exception
     */
    public function import(Fixture $fixture): void
    {
        if ($this->mongoDbImporter !== null && MongoDbDriver::getUrl($this->connection) !== null) {
            ($this->mongoDbImporter)()->import($fixture);

            return;
        }

        $data = $fixture->load();

        $tablesList = array_keys($data);
        if (!$fixture instanceof AppendOnlyFixture) {
            // truncate all tables, even the ones initially empty (some tests are affected by this)
            $this->truncateTables(array_reverse($tablesList));
        }

        $nonEmptyTablesData = array_filter(
            $data,
            static function ($tableData): bool {
                return !empty($tableData);
            }
        );
        $exponentialNames = NamesMiddleware::isUsedBy($this->connection) ? new ExponentialNames() : null;
        foreach ($nonEmptyTablesData as $table => $rows) {
            foreach ($rows as $row) {
                if ($exponentialNames !== null) {
                    $row = $this->getStoredRow($exponentialNames, $table, $row);
                }
                $this->connection->insert($table, $row);
            }
        }

        if ($this->connection->getDatabasePlatform()->supportsSequences()) {
            $this->resetSequences($tablesList);
        }
    }

    /**
     * The row as Exponential stores it. The connection translates the names of tables and columns, but not values.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function getStoredRow(
        ExponentialNames $names,
        string $table,
        array $row
    ): array {
        if (isset($row['data_type_string'])) {
            $row['data_type_string'] = $names->getStoredFieldType($row['data_type_string']);
        }
        if ($table === 'ibexa_object_state_group' && isset($row['identifier'])) {
            $row['identifier'] = $names->getStoredObjectStateGroup($row['identifier']);
        }

        return $row;
    }

    /**
     * @param string[] $tables a list of table names
     *
     * @throws Exception
     */
    private function truncateTables(array $tables): void
    {
        $dbPlatform = $this->connection->getDatabasePlatform();

        foreach ($tables as $table) {
            try {
                // Cleanup before inserting (using TRUNCATE for speed, however not possible to rollback)
                $this->connection->executeStatement(
                    $dbPlatform->getTruncateTableSql($this->connection->quoteSingleIdentifier($table))
                );
            } catch (DBALException) {
                // Fallback to DELETE if TRUNCATE failed (because of FKs for instance)
                $this->connection->createQueryBuilder()->delete($table)->executeStatement();
            }
        }
    }

    /**
     * Reset database sequences, if needed.
     *
     * @param string[] $affectedTables
     *
     * @throws Exception
     */
    private function resetSequences(array $affectedTables): void
    {
        foreach ($this->getSequenceResetStatements($affectedTables) as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    /**
     * Obtain SQL statements for resetting sequences associated with affected tables.
     *
     * Note: current implementation is probably not the best way to do it.
     *       It should be DBMS-specific, but let's avoid over-engineering it (more) until needed.
     *
     * @param string[] $affectedTables the list of tables which need their sequences reset
     *
     * @return iterable<string, string> list of SQL statements
     *
     * @throws Exception
     */
    private function getSequenceResetStatements(array $affectedTables): iterable
    {
        // note: prepared statements don't work for table names
        $queryTemplate = 'SELECT setval(\'%s\', %s) FROM %s';

        $unvisitedTables = array_diff($affectedTables, array_keys(self::$resetSequenceStatements));
        $schemaManager = $this->connection->createSchemaManager();

        foreach ($unvisitedTables as $tableName) {
            $columns = $schemaManager->listTableColumns($tableName);
            $column = $this->findAutoincrementColumn($columns);

            if ($column === null) {
                self::$resetSequenceStatements[$tableName] = null;

                continue;
            }

            $columnName = $column->getName();
            $sequenceName = "{$tableName}_{$columnName}_seq";

            self::$resetSequenceStatements[$tableName] = sprintf(
                $queryTemplate,
                $sequenceName,
                sprintf('MAX(%s)', $this->connection->quoteSingleIdentifier($columnName)),
                $this->connection->quoteSingleIdentifier($tableName)
            );
        }

        // Return sequence change commands for affected tables
        $result = array_intersect_key(self::$resetSequenceStatements, array_fill_keys($affectedTables, true));

        return array_filter($result);
    }

    /**
     * @param array<Column> $columns
     */
    private function findAutoincrementColumn(array $columns): ?Column
    {
        foreach ($columns as $column) {
            // Doctrine reports only identity columns. The ids in the tables of Exponential are SERIAL columns.
            $default = $column->getDefault();
            if ($column->getAutoincrement() || (is_string($default) && str_starts_with($default, 'nextval('))) {
                return $column;
            }
        }

        return null;
    }
}
