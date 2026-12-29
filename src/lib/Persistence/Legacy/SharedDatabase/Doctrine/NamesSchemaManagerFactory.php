<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\SchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;

/**
 * Lets Doctrine see the tables of a database with the names of Exponential as the platform calls them.
 *
 * @see NamesMiddleware
 */
final readonly class NamesSchemaManagerFactory implements SchemaManagerFactory
{
    public function __construct(
        private SchemaManagerFactory $innerFactory,
        private ExponentialNames $names
    ) {}

    /**
     * @return AbstractSchemaManager<AbstractPlatform>
     */
    public function createSchemaManager(Connection $connection): AbstractSchemaManager
    {
        return new NamesSchemaManager(
            $connection,
            $connection->getDatabasePlatform(),
            $this->innerFactory->createSchemaManager($connection),
            $this->names
        );
    }
}
