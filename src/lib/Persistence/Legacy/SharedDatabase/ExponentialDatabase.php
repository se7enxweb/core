<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManager;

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
    public static function isUsedBy(Connection $connection): bool
    {
        // A failed query would end the transaction on PostgreSQL
        if (!self::hasTables($connection, [self::SITE_DATA_TABLE])) {
            return false;
        }

        return self::isNamedIn($connection->fetchFirstColumn('SELECT name FROM ' . self::SITE_DATA_TABLE));
    }

    public static function isUsedByStorage(Storage $storage): bool
    {
        return self::isNamedIn(array_column($storage->findColumns(self::SITE_DATA_TABLE, ['name'], []), 'name'));
    }

    /**
     * @param array<mixed> $names of the values in the table for site data
     */
    private static function isNamedIn(array $names): bool
    {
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
     * @param string[] $tables names in Exponential
     */
    public static function hasTables(
        Connection $connection,
        array $tables
    ): bool {
        if (NamesMiddleware::isUsedBy($connection)) {
            $tables = array_map((new ExponentialNames())->getPlatformTable(...), $tables);
        }
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            return $connection->createSchemaManager()->tablesExist($tables);
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * Tables of the platform beside those of Exponential, when the platform is set to use those of Exponential.
     *
     * @return list<string> lower-case names
     */
    public static function getUnreachableTableNames(Connection $connection): array
    {
        $schemaManager = $connection->createSchemaManager();
        if (!$schemaManager instanceof NamesSchemaManager) {
            return [];
        }

        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            return $schemaManager->introspectUnreachableTableNames();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * Without the filter of the project, which may hide tables from Doctrine.
     *
     * @return list<non-empty-string> as they are named in the database
     */
    public static function getTableNames(Connection $connection): array
    {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            return array_map(
                static fn (OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(),
                array_values($connection->createSchemaManager()->introspectTableNames())
            );
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
