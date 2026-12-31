<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Pdo\Mysql;

/**
 * MySQL and MariaDB.
 *
 * @internal
 */
final class MySqlCopyEngine implements CopyEngine
{
    /** A slow target may keep the server waiting between two rows; it gives up after a minute otherwise */
    private const int WRITE_TIMEOUT = 3600;

    public function getSourceParams(array $params): array
    {
        if (($params['driver'] ?? '') !== 'pdo_mysql') {
            throw new CopyRefusedException(
                'Tables of any size can only be read with the PHP extension pdo_mysql. '
                . 'Start DATABASE_URL with mysql:// while this command runs.'
            );
        }

        $params['driverOptions'] = [Mysql::ATTR_USE_BUFFERED_QUERY => false] + ($params['driverOptions'] ?? []);

        return $params;
    }

    public function startSnapshot(Connection $connection): void
    {
        $connection->executeStatement('SET SESSION net_write_timeout = ' . self::WRITE_TIMEOUT);
        $connection->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->executeStatement('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    }

    public function endSnapshot(Connection $connection): void
    {
        $connection->executeStatement('ROLLBACK');
    }

    public function readRows(
        Connection $connection,
        string $sql
    ): iterable {
        $result = $connection->executeQuery($sql);
        try {
            yield from $result->iterateNumeric();
        } finally {
            // No other statement can run before the rest of the rows is given up
            $result->free();
        }
    }

    public function prepareTarget(Connection $connection): void
    {
        // An id of 0 is a value like any other here, and a value that does not fit is an error
        $connection->executeStatement(
            "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'"
        );
    }

    public function getMaximumParameters(): int
    {
        return 65535;
    }

    public function readCounters(Connection $connection): array
    {
        if (!$connection->getDatabasePlatform() instanceof MariaDBPlatform) {
            // MySQL answers from statistics that are up to a day old otherwise
            $connection->executeStatement('SET SESSION information_schema_stats_expiry = 0');
        }

        return array_map('intval', $connection->fetchAllKeyValue(
            'SELECT table_name, auto_increment FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND auto_increment IS NOT NULL'
        ));
    }

    public function setCounter(
        Connection $connection,
        string $table,
        string $column,
        int $nextId
    ): void {
        $connection->executeStatement(sprintf(
            'ALTER TABLE %s AUTO_INCREMENT = %d',
            $connection->quoteSingleIdentifier($table),
            $nextId
        ));
    }

    public function findUncopied(Connection $connection): array
    {
        // MySQL has them since 8.0.16. MariaDB adds one to each column with JSON
        $isMariaDb = $connection->getDatabasePlatform() instanceof MariaDBPlatform;
        $checks = $isMariaDb || version_compare((string)$connection->fetchOne('SELECT VERSION()'), '8.0.16', '>=')
            ? " UNION ALL SELECT CONCAT('check ', constraint_name) FROM information_schema.check_constraints"
                . " WHERE constraint_schema = DATABASE() AND check_clause NOT LIKE 'json_valid(%'"
            : '';

        return array_values(array_map('strval', $connection->fetchFirstColumn(
            "SELECT CONCAT('view ', table_name) FROM information_schema.views WHERE table_schema = DATABASE()"
            . " UNION ALL SELECT CONCAT('trigger ', trigger_name) FROM information_schema.triggers"
            . ' WHERE trigger_schema = DATABASE()'
            . " UNION ALL SELECT CONCAT(LOWER(routine_type), ' ', routine_name) FROM information_schema.routines"
            . ' WHERE routine_schema = DATABASE()'
            . " UNION ALL SELECT CONCAT('calculation of the column ', table_name, '.', column_name)"
            . " FROM information_schema.columns WHERE table_schema = DATABASE() AND generation_expression <> ''"
            . $checks
        )));
    }

    public function describeSnapshotLimits(Connection $connection): ?string
    {
        $tables = array_map('strval', $connection->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            . " AND table_type = 'BASE TABLE' AND engine <> 'InnoDB' ORDER BY table_name"
        ));

        return $tables === [] ? null : sprintf(
            'These tables do not use InnoDB, so that a change during the copy can be in it by half: %s.',
            implode(', ', $tables)
        );
    }
}
