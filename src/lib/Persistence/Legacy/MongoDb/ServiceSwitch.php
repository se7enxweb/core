<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb;

use Closure;
use Doctrine\DBAL\Connection;

/**
 * Gives a service for SQL or its partner for MongoDB, depending on the database of the repository.
 *
 * The address of the database is known only when a request is served, so the container cannot make this choice.
 *
 * @internal
 */
final readonly class ServiceSwitch
{
    public function __construct(private Connection $connection) {}

    public function choose(
        Closure $sql,
        Closure $mongoDb
    ): object {
        return ConnectionProvider::isMongoDb($this->connection) ? $mongoDb() : $sql();
    }
}
