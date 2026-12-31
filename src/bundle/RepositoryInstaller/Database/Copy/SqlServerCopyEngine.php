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
final class SqlServerCopyEngine implements CopyEngine
{
    public function getSourceParams(array $params): array
    {
        if (($params['driver'] ?? '') !== 'sqlsrv') {
            throw new CopyRefusedException(
                'SQL Server can only be copied with the PHP extension sqlsrv. Start its address with sqlsrv://.'
            );
        }

        $params['driverOptions'] = [
            'ReturnDatesAsStrings' => true,
            // ".5" otherwise
            'FormatDecimals' => true,
        ] + ($params['driverOptions'] ?? []);

        return $params;
    }

    public function startSnapshot(Connection $connection): void
    {
        if ($this->hasSnapshots($connection)) {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL SNAPSHOT');
        }
        $connection->beginTransaction();
    }

    public function endSnapshot(Connection $connection): void
    {
        $connection->rollBack();
    }

    public function readRows(
        Connection $connection,
        string $sql
    ): iterable {
        $count = 0;
        $result = $connection->executeQuery($sql);
        try {
            foreach ($result->iterateNumeric() as $row) {
                ++$count;
                // Binary values are streams, which can be read once
                yield array_map(
                    static fn (mixed $value): mixed => is_resource($value) ? (string)stream_get_contents($value) : $value,
                    $row
                );
            }
        } finally {
            $result->free();
        }

        // To Doctrine, an error between two rows looks like the last row
        if ((int)$connection->fetchOne("SELECT COUNT_BIG(*) FROM ($sql) AS all_rows") !== $count) {
            throw new CopyRefusedException(
                'A table could not be read to its end, or somebody saved in it meanwhile. '
                . 'Check the connection and that the site is in maintenance, then run the command again.'
            );
        }
    }

    public function prepareTarget(Connection $connection): void
    {
        // Nothing to set
    }

    public function getMaximumParameters(): int
    {
        // The server takes 2100, and the extension needs some of its own
        return 2000;
    }

    public function readCounters(Connection $connection): array
    {
        return array_map('intval', $connection->fetchAllKeyValue(
            'SELECT t.name, CASE WHEN c.last_value IS NULL THEN IDENT_CURRENT(QUOTENAME(SCHEMA_NAME()) + \'.\' + QUOTENAME(t.name))'
            . ' ELSE CONVERT(BIGINT, c.last_value) + CONVERT(BIGINT, c.increment_value) END'
            . ' FROM sys.identity_columns c JOIN sys.tables t ON t.object_id = c.object_id WHERE t.schema_id = SCHEMA_ID()'
        ));
    }

    /**
     * After this statement, a table that never had a row begins with the number itself, and any other one behind it.
     * An empty table does not tell which it is, and may leave out one id: better than giving one out again.
     */
    public function setCounter(
        Connection $connection,
        string $table,
        string $column,
        int $nextId
    ): void {
        $name = $connection->quoteSingleIdentifier($table);
        $hasRows = $connection->fetchOne("SELECT TOP 1 1 FROM $name") !== false;
        $connection->executeStatement(sprintf(
            'DBCC CHECKIDENT (%s, RESEED, %d) WITH NO_INFOMSGS',
            $connection->quote($name),
            $hasRows ? $nextId - 1 : $nextId
        ));
    }

    public function findUncopied(Connection $connection): array
    {
        return array_values(array_map('strval', $connection->fetchFirstColumn(
            "SELECT CASE type WHEN 'V' THEN 'view ' WHEN 'TR' THEN 'trigger ' WHEN 'P' THEN 'procedure '"
            . " WHEN 'SO' THEN 'sequence ' ELSE 'function ' END + name FROM sys.objects"
            . " WHERE schema_id = SCHEMA_ID() AND is_ms_shipped = 0 AND type IN ('V', 'TR', 'P', 'SO', 'FN', 'IF', 'TF')"
            . " UNION ALL SELECT 'calculation of the column ' + OBJECT_NAME(c.object_id) + '.' + c.name"
            . ' FROM sys.computed_columns c JOIN sys.tables t ON t.object_id = c.object_id WHERE t.schema_id = SCHEMA_ID()'
            . " UNION ALL SELECT 'check ' + name FROM sys.check_constraints WHERE schema_id = SCHEMA_ID()"
            // Doctrine reads all columns of an index as its key, in ascending order
            . " UNION ALL SELECT DISTINCT 'order or added columns of the index ' + t.name + '.' + i.name"
            . ' FROM sys.index_columns c JOIN sys.indexes i ON i.object_id = c.object_id AND i.index_id = c.index_id'
            . ' JOIN sys.tables t ON t.object_id = c.object_id'
            . ' WHERE t.schema_id = SCHEMA_ID() AND (c.is_included_column = 1 OR c.is_descending_key = 1)'
            // It makes unique indexes with IS NOT NULL for each column, as they work on other databases
            . " UNION ALL SELECT 'condition of the index ' + t.name + '.' + i.name"
            . ' FROM sys.indexes i JOIN sys.tables t ON t.object_id = i.object_id'
            . ' WHERE t.schema_id = SCHEMA_ID() AND i.has_filter = 1'
            . " AND (i.is_unique = 0 OR i.filter_definition LIKE '%[=<>]%' OR i.filter_definition LIKE '% IN (%'"
            . " OR i.filter_definition LIKE '% IS NULL%')"
        )));
    }

    public function describeSnapshotLimits(Connection $connection): ?string
    {
        return $this->hasSnapshots($connection)
            ? null
            : 'The old database does not allow snapshots, so that a change during the copy can be in it by half. '
                . 'An administrator can allow them: ALTER DATABASE ... SET ALLOW_SNAPSHOT_ISOLATION ON.';
    }

    private function hasSnapshots(Connection $connection): bool
    {
        return (int)$connection->fetchOne(
            'SELECT snapshot_isolation_state FROM sys.databases WHERE database_id = DB_ID()'
        ) === 1;
    }
}
