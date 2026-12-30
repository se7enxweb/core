<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\IO\IOMetadataHandler;

use Doctrine\DBAL\Connection;
use Ibexa\Core\IO\IOMetadataHandler;
use Ibexa\Core\IO\UrlDecorator;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;

/**
 * The connection of the cluster is set on its own, so it can be another database than the one with the content.
 *
 * @internal
 */
final readonly class ClusterFactory
{
    public function __construct(private ConnectionProvider $connectionProvider) {}

    public function create(
        Connection $connection,
        ?UrlDecorator $urlDecorator = null
    ): IOMetadataHandler {
        return ConnectionProvider::isMongoDb($connection)
            ? new MongoDbCluster($this->connectionProvider->getConnection($connection), $urlDecorator)
            : new LegacyDFSCluster($connection, $urlDecorator);
    }
}
