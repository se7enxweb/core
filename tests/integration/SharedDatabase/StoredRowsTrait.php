<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Integration\Core\StoredRows;

/**
 * The rows of a shared database by the names of the platform, in SQL and in MongoDB.
 */
trait StoredRowsTrait
{
    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private static function getStoredRows(): StoredRows
    {
        $connection = self::getConnection();
        if (MongoDbDriver::getUrl($connection) === null) {
            return new StoredRows($connection, null);
        }
        $storage = self::getContainer()->get('test.' . Storage::class);
        self::assertInstanceOf(Storage::class, $storage);

        return new StoredRows($connection, $storage);
    }

    /**
     * @param array<string, int|string> $criteria
     * @param string[] $columns all of them without any
     *
     * @return list<array<string, mixed>> sorted by the columns, as the two kinds of databases give no order of their own
     */
    private static function readRows(
        string $table,
        array $criteria = [],
        array $columns = []
    ): array {
        $rows = [];
        foreach (self::getStoredRows()->find($table, $criteria) as $row) {
            ksort($row);
            if ($columns !== []) {
                $row = array_replace(array_flip($columns), array_intersect_key($row, array_flip($columns)));
            }
            $rows[] = $row;
        }
        sort($rows);

        return $rows;
    }
}
