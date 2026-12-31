<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Connection;

/**
 * @internal
 */
final class SqliteCopyEngine implements CopyEngine
{
    public function getSourceParams(array $params): array
    {
        return $params;
    }

    public function startSnapshot(Connection $connection): void
    {
        $connection->executeStatement('PRAGMA busy_timeout = 60000');
        $connection->executeStatement('PRAGMA query_only = ON');
        $connection->executeStatement('BEGIN');
        // SQLite takes the snapshot when the transaction reads for the first time
        $connection->fetchOne('SELECT COUNT(*) FROM sqlite_master');
    }

    public function endSnapshot(Connection $connection): void
    {
        $connection->executeStatement('ROLLBACK');
    }

    public function readRows(
        Connection $connection,
        string $sql
    ): iterable {
        return $connection->iterateNumeric($sql);
    }

    public function prepareTarget(Connection $connection): void
    {
        $connection->executeStatement('PRAGMA busy_timeout = 60000');
        // The tables get their keys at once, and the rows come in any order
        $connection->executeStatement('PRAGMA foreign_keys = OFF');
    }

    public function getMaximumParameters(): int
    {
        return 32766;
    }

    public function readCounters(Connection $connection): array
    {
        if ((int)$connection->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_sequence'") === 0) {
            return [];
        }

        return array_map(
            static fn (mixed $lastId): int => (int)$lastId + 1,
            $connection->fetchAllKeyValue('SELECT name, seq FROM sqlite_sequence')
        );
    }

    public function setCounter(
        Connection $connection,
        string $table,
        string $column,
        int $nextId
    ): void {
        $connection->executeStatement('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
        $connection->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$table, $nextId - 1]);
    }

    /**
     * Tables of a full-text index are made from the rows of another table.
     */
    public function findUncopied(Connection $connection): array
    {
        $checks = [];
        foreach ($connection->fetchAllKeyValue("SELECT name, sql FROM sqlite_master WHERE type = 'table'") as $table => $sql) {
            if (preg_match('/\bCHECK\s*\(/i', (string)$sql) === 1) {
                $checks[] = 'checks of the table ' . $table;
            }
        }

        return array_values(array_map('strval', [...$checks, ...$connection->fetchFirstColumn(
            "SELECT CASE type WHEN 'table' THEN 'full-text index' ELSE type END || ' ' || name FROM sqlite_master"
            . " WHERE type IN ('view', 'trigger') OR (type = 'table' AND sql LIKE 'CREATE VIRTUAL TABLE%')"
            // Doctrine does not see a UNIQUE inside of CREATE TABLE
            . " UNION ALL SELECT DISTINCT 'unique columns of the table ' || t.name FROM sqlite_master t"
            . " JOIN pragma_index_list(t.name) i WHERE t.type = 'table' AND i.origin = 'u'"
        )]));
    }

    public function describeSnapshotLimits(Connection $connection): ?string
    {
        return null;
    }
}
