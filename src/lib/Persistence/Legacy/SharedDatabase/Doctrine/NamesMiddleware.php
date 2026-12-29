<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;

/**
 * Lets the platform work on a database with the names of Exponential.
 *
 * The platform keeps its own names in every statement and result; the ones sent to the database have those of
 * {@see ExponentialNames}. A connection needs {@see NamesSchemaManagerFactory} as well, for what Doctrine reads about
 * the tables.
 *
 * It has to be the outermost middleware, so that the driver of a database and everything that belongs to it work with
 * the names that exist: Doctrine wraps the driver in the order of the list, so it comes last, with the lowest priority.
 */
final readonly class NamesMiddleware implements Middleware
{
    /** The priority of the tag "doctrine.middleware" */
    public const int PRIORITY = -1000;

    public function __construct(
        private ExponentialNames $names
    ) {}

    public function wrap(Driver $driver): Driver
    {
        return new NamesDriver($driver, $this->names);
    }

    /**
     * True when the database behind the connection has the names of Exponential.
     */
    public static function isUsedBy(Connection $connection): bool
    {
        foreach ($connection->getConfiguration()->getMiddlewares() as $middleware) {
            if ($middleware instanceof self) {
                return true;
            }
        }

        return false;
    }
}
