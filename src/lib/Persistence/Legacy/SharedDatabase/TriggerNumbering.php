<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\OraclePlatform;

/**
 * Finds the tables whose rows get their number from a trigger and a sequence on Oracle, as those of Exponential do.
 *
 * Doctrine sees nothing of it in the columns, unlike an identity column or a sequence as the default, see
 * {@see GeneratedColumn}.
 *
 * @internal
 */
final class TriggerNumbering
{
    private function __construct() {}

    /**
     * @return array<string, list<string>> the columns the trigger can set, by table, in small letters as they are named
     *                                     in the database; empty on every other database
     *
     * @throws Exception
     */
    public static function find(Connection $connection): array
    {
        if (!$connection->getDatabasePlatform() instanceof OraclePlatform) {
            return [];
        }

        $rows = $connection->fetchAllNumeric(
            <<<'SQL'
                SELECT DISTINCT T.TABLE_NAME, C.COLUMN_NAME
                  FROM USER_TRIGGERS T
                  JOIN USER_DEPENDENCIES D
                    ON D.NAME = T.TRIGGER_NAME AND D.TYPE = 'TRIGGER' AND D.REFERENCED_TYPE = 'SEQUENCE'
                  JOIN USER_TRIGGER_COLS C
                    ON C.TRIGGER_NAME = T.TRIGGER_NAME AND C.COLUMN_USAGE LIKE '%NEW%OUT%'
                 WHERE T.TRIGGERING_EVENT LIKE '%INSERT%' AND T.STATUS = 'ENABLED' AND T.TABLE_NAME NOT LIKE 'BIN$%'
                 ORDER BY T.TABLE_NAME, C.COLUMN_NAME
                SQL
        );
        $columns = [];
        foreach ($rows as [$table, $column]) {
            $columns[strtolower((string)$table)][] = strtolower((string)$column);
        }

        return $columns;
    }
}
