<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb;

use Doctrine\DBAL\Connection as DoctrineConnection;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use LogicException;

/**
 * Gives the connection to MongoDB that belongs to a connection of Doctrine.
 *
 * Connections with the same address share one, so that all of them take part in the same transaction.
 *
 * @internal
 */
final class ConnectionProvider
{
    /** @var array<string, Connection> */
    private array $connections = [];

    public static function isMongoDb(DoctrineConnection $connection): bool
    {
        // Sites on SQL may still have a version of doctrine-schema that has no driver for MongoDB
        return class_exists(MongoDbDriver::class) && MongoDbDriver::getUrl($connection) !== null;
    }

    public function getSettings(DoctrineConnection $connection): ConnectionSettings
    {
        return ConnectionSettings::fromUrl($this->getUrl($connection));
    }

    public function getConnection(DoctrineConnection $connection): Connection
    {
        return $this->connections[$this->getUrl($connection)] ??= new Connection($this->getSettings($connection));
    }

    private function getUrl(DoctrineConnection $connection): string
    {
        return MongoDbDriver::getUrl($connection)
            ?? throw new LogicException('The connection is one to an SQL database');
    }
}
