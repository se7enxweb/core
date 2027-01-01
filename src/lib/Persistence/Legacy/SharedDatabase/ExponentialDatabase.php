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
    /** Tables of every Exponential database, none of which the platform has. */
    public const array TABLES = [
        'ezoperation_memento',
        'ezpending_actions',
        'ezsession',
        'eztrigger',
        'ezworkflow',
    ];

    private const string SITE_DATA_TABLE = 'ezsite_data';

    /**
     * Exponential records its version as "ezpublish-version", the platform records "ibexa-release"
     * ("ezplatform-release" before version 4). A database that was upgraded to the platform has both.
     */
    public static function isUsedBy(
        Connection $connection,
        string $siteDataTable = self::SITE_DATA_TABLE
    ): bool {
        // A failed query would end the transaction on PostgreSQL
        if (!self::hasTables($connection, [$siteDataTable])) {
            return false;
        }

        $names = $connection->fetchFirstColumn('SELECT name FROM ' . $siteDataTable);

        return in_array('ezpublish-version', $names, true)
            && array_intersect(['ibexa-release', 'ezplatform-release'], $names) === [];
    }

    /**
     * True when the database has a table only Exponential creates, whatever version is recorded in it.
     */
    public static function hasOwnTables(Connection $connection): bool
    {
        foreach (self::TABLES as $table) {
            if (self::hasTables($connection, [$table])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Without the filter of the project, which may hide the tables of Exponential from Doctrine.
     *
     * @param string[] $tables
     */
    public static function hasTables(
        Connection $connection,
        array $tables
    ): bool {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(null);
        try {
            return $connection->createSchemaManager()->tablesExist($tables);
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
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static function (): bool {
            return true;
        });
        try {
            return array_values(array_map(
                static function (string $name): string {
                    // PostgreSQL quotes reserved words and prefixes tables outside the search path
                    return strtolower(trim($name, '"`'));
                },
                $connection->createSchemaManager()->listTableNames()
            ));
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
