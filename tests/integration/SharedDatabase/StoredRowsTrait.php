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
    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function getStoredRows(): StoredRows
    {
        $connection = $this->getConnection();
        if (MongoDbDriver::getUrl($connection) === null) {
            return new StoredRows($connection, null);
        }
        $storage = self::getContainer()->get('test.' . Storage::class);
        self::assertInstanceOf(Storage::class, $storage);

        return new StoredRows($connection, $storage);
    }
}
