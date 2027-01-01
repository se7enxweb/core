<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;

/**
 * Tells a database that belongs to an Exponential installation from one of the platform.
 *
 * @internal
 */
final class ExponentialDatabase
{
    private const SITE_DATA_TABLE = 'ezsite_data';

    /**
     * Exponential records its version as "ezpublish-version", the platform records "ibexa-release"
     * ("ezplatform-release" before version 4). A database that was upgraded to the platform has both.
     */
    public static function isUsedBy(Connection $connection): bool
    {
        // A failed query would end the transaction on PostgreSQL
        if (!self::hasTables($connection, [self::SITE_DATA_TABLE])) {
            return false;
        }

        $names = $connection->fetchFirstColumn('SELECT name FROM ' . self::SITE_DATA_TABLE);

        return in_array('ezpublish-version', $names, true)
            && array_intersect(['ibexa-release', 'ezplatform-release'], $names) === [];
    }

    /**
     * Without the filter of the project ("schema_filter"), which may hide tables from Doctrine.
     *
     * @param string[] $tables
     */
    public static function hasTables(
        Connection $connection,
        array $tables
    ): bool {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static function (): bool {
            return true;
        });
        try {
            return $connection->getSchemaManager()->tablesExist($tables);
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * The names of all tables in lower case, also of those the filter of the project hides from Doctrine.
     *
     * @return list<string>
     */
    public static function getTableNames(Connection $connection): array
    {
        return array_keys(self::getTables($connection));
    }

    /**
     * @return array<string, string> the name in lower case => the name as Doctrine knows it
     */
    public static function getTables(Connection $connection): array
    {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static function (): bool {
            return true;
        });
        try {
            $tables = [];
            foreach ($connection->getSchemaManager()->listTableNames() as $name) {
                // PostgreSQL quotes reserved words and prefixes tables outside the search path
                $tables[strtolower(trim($name, '"`'))] = $name;
            }

            return $tables;
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
