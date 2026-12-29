<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;

/**
 * Tells a database that belongs to an Exponential installation from one of the platform.
 *
 * @internal
 */
final class ExponentialDatabase
{
    private const string SITE_DATA_TABLE = 'ezsite_data';

    /**
     * Exponential records its version as "ezpublish-version", the platform records "ibexa-release"
     * ("ezplatform-release" before version 4). A database that was upgraded to the platform has both.
     */
    public static function isUsedBy(Connection $connection): bool
    {
        // A failed query would end the transaction on PostgreSQL
        if (!self::hasSiteDataTable($connection)) {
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
     * Without the filter of the project, which may hide the tables of Exponential from Doctrine.
     */
    private static function hasSiteDataTable(Connection $connection): bool
    {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            return $connection->createSchemaManager()->tableExists(
                NamesMiddleware::isUsedBy($connection) ? 'ibexa_site_data' : self::SITE_DATA_TABLE
            );
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
