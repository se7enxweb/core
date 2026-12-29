<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Finds the tables Doctrine cannot read, in a database that other software shares.
 *
 * SQLite allows columns without a type, and Doctrine fails on the first one, in whatever table it is. The Exponential
 * kernel has such columns: the full-text index of its audit log is a virtual table, with tables of its own. The
 * platform uses none of them.
 */
final class UntypedTables
{
    private function __construct() {}

    /**
     * @return array<string, non-empty-list<string>> the columns without a type by table, as they are named in the database
     *
     * @throws Exception
     */
    public static function find(Connection $connection): array
    {
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // The other databases have a type for every column
            return [];
        }

        $columns = [];
        $rows = $connection->fetchAllNumeric(
            'SELECT t.name, c.name FROM sqlite_master t JOIN pragma_table_info(t.name) c'
            . " WHERE t.type = 'table' AND c.type = '' ORDER BY t.name, c.cid"
        );
        foreach ($rows as [$table, $column]) {
            $columns[(string)$table][] = (string)$column;
        }

        return $columns;
    }
}
