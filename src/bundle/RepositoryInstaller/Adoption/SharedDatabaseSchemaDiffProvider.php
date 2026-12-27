<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\DBALSchemaDiffProvider;
use Doctrine\Migrations\Provider\LazySchemaDiffProvider;
use Doctrine\Migrations\Provider\SchemaDiffProvider;

/**
 * Doctrine's own schema provider, for a database other software shares ({@see ForeignColumnTypes}).
 */
final class SharedDatabaseSchemaDiffProvider implements SchemaDiffProvider
{
    private Connection $connection;

    private ?SchemaDiffProvider $innerProvider = null;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function createFromSchema(): Schema
    {
        return $this->getInnerProvider()->createFromSchema();
    }

    public function createToSchema(Schema $fromSchema): Schema
    {
        return $this->getInnerProvider()->createToSchema($fromSchema);
    }

    /**
     * @return string[]
     */
    public function getSqlDiffToMigrate(
        Schema $fromSchema,
        Schema $toSchema
    ): array {
        return $this->getInnerProvider()->getSqlDiffToMigrate($fromSchema, $toSchema);
    }

    private function getInnerProvider(): SchemaDiffProvider
    {
        if ($this->innerProvider === null) {
            ForeignColumnTypes::register($this->connection);
            $this->innerProvider = LazySchemaDiffProvider::fromDefaultProxyFactoryConfiguration(
                new DBALSchemaDiffProvider(
                    $this->connection->getSchemaManager(),
                    $this->connection->getDatabasePlatform()
                )
            );
        }

        return $this->innerProvider;
    }
}
