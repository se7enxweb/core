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
final class PostgreSqlCopyEngine implements CopyEngine
{
    private const string CURSOR = 'exponential_rows';

    private const int FIRST_ROWS = 20;

    private const int MAXIMUM_ROWS = 1000;

    private const int WANTED_BYTES = 4_000_000;

    public function getSourceParams(array $params): array
    {
        return $params;
    }

    public function startSnapshot(Connection $connection): void
    {
        $connection->executeStatement('BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    }

    public function endSnapshot(Connection $connection): void
    {
        $connection->executeStatement('ROLLBACK');
    }

    /**
     * PHP gets the whole result of a query at once, so the rows are asked for in portions.
     */
    public function readRows(
        Connection $connection,
        string $sql
    ): iterable {
        $connection->executeStatement('DECLARE ' . self::CURSOR . ' NO SCROLL CURSOR FOR ' . $sql);
        $wanted = self::FIRST_ROWS;
        do {
            $rows = $connection->fetchAllNumeric(sprintf('FETCH FORWARD %d FROM %s', $wanted, self::CURSOR));
            $bytes = 1;
            foreach ($rows as $row) {
                $bytes += $this->getSize($row);
                yield $row;
            }
            $isLast = count($rows) < $wanted;
            $fitting = (int)(self::WANTED_BYTES * max(1, count($rows)) / $bytes);
            $wanted = max(1, min($wanted * 4, $fitting, self::MAXIMUM_ROWS));
        } while (!$isLast);
        $connection->executeStatement('CLOSE ' . self::CURSOR);
    }

    public function prepareTarget(Connection $connection): void
    {
        // Nothing to set
    }

    public function getMaximumParameters(): int
    {
        return 65535;
    }

    public function readCounters(Connection $connection): array
    {
        $counters = [];
        foreach ($this->fetchSequences($connection) as $table => $sequence) {
            // The name is already written as the server needs it
            $state = $connection->fetchNumeric(
                'SELECT last_value, CASE WHEN is_called THEN 1 ELSE 0 END FROM ' . $sequence
            );
            if ($state !== false) {
                $counters[$table] = (int)$state[0] + (int)$state[1];
            }
        }

        return $counters;
    }

    public function setCounter(
        Connection $connection,
        string $table,
        string $column,
        int $nextId
    ): void {
        $connection->executeStatement(sprintf(
            'SELECT setval(pg_get_serial_sequence(%s, %s), %d, false)',
            $connection->quote($connection->quoteSingleIdentifier($table)),
            $connection->quote($column),
            $nextId
        ));
    }

    public function findUncopied(Connection $connection): array
    {
        return array_values(array_map('strval', $connection->fetchFirstColumn(
            "SELECT 'view ' || c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace"
            . " WHERE n.nspname = current_schema() AND c.relkind IN ('v', 'm')"
            . " UNION ALL SELECT 'trigger ' || t.tgname FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid"
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND NOT t.tgisinternal'
            . " UNION ALL SELECT 'function ' || p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace"
            . ' WHERE n.nspname = current_schema()'
            . " AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.deptype = 'e')"
            . " UNION ALL SELECT 'check ' || c.conname FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace"
            . " WHERE n.nspname = current_schema() AND c.contype = 'c'"
            // Doctrine does not see those of an expression
            . " UNION ALL SELECT 'index ' || c.relname FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid"
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND i.indexprs IS NOT NULL'
        )));
    }

    public function describeSnapshotLimits(Connection $connection): ?string
    {
        return null;
    }

    /**
     * Exponential gives its columns a sequence as the default, which PostgreSQL does not count as part of the table.
     *
     * @return array<string, string> name of the sequence by table
     */
    private function fetchSequences(Connection $connection): array
    {
        return array_filter(array_map('strval', $connection->fetchAllKeyValue(
            "SELECT c.relname, COALESCE(pg_get_serial_sequence(quote_ident(n.nspname) || '.' || quote_ident(c.relname), a.attname),"
            . " substring(pg_get_expr(d.adbin, d.adrelid) from 'nextval\\(''([^'']+)'''))"
            . ' FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace'
            . ' LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum'
            . " WHERE n.nspname = current_schema() AND c.relkind = 'r' AND a.attnum > 0 AND NOT a.attisdropped"
            . " AND (a.attidentity <> '' OR pg_get_expr(d.adbin, d.adrelid) LIKE 'nextval(%')"
        )));
    }

    /**
     * @param list<mixed> $row
     */
    private function getSize(array $row): int
    {
        $size = 0;
        foreach ($row as $value) {
            $size += match (true) {
                is_string($value) => strlen($value),
                is_resource($value) => (int)(fstat($value)['size'] ?? 0),
                default => 8,
            };
        }

        return $size;
    }
}
