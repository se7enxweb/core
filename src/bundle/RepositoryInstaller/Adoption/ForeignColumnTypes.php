<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;

/**
 * Lets Doctrine read a database that other software shares.
 *
 * Doctrine refuses to introspect a database as soon as one column of any table has a type it does not know. The
 * Exponential kernel has such columns on SQLite (the full-text index of its audit log is a virtual table, whose
 * columns have no type at all), and every migration that looks at the schema would fail on them. The types are read
 * as text: only tables of the platform are ever compared or changed, never the tables these columns belong to.
 */
final class ForeignColumnTypes
{
    private function __construct() {}

    public static function register(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        if (!$platform instanceof SqlitePlatform) {
            // MySQL, MariaDB and PostgreSQL name every type; Doctrine knows those the Exponential kernel uses.
            return;
        }

        self::registerAsText($platform, '');
    }

    /**
     * @throws DBALException
     */
    private static function registerAsText(
        AbstractPlatform $platform,
        string $databaseType
    ): void {
        if (!$platform->hasDoctrineTypeMappingFor($databaseType)) {
            $platform->registerDoctrineTypeMapping($databaseType, 'text');
        }
    }
}
