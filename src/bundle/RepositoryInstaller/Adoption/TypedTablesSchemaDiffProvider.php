<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\DBALSchemaDiffProvider;
use Doctrine\Migrations\Provider\SchemaDiffProvider;

/**
 * Doctrine's own schema provider, without the tables it cannot read ({@see UntypedTables}).
 */
final readonly class TypedTablesSchemaDiffProvider implements SchemaDiffProvider
{
    private SchemaDiffProvider $innerProvider;

    public function __construct(
        private Connection $connection
    ) {
        $this->innerProvider = new DBALSchemaDiffProvider(
            $connection->createSchemaManager(),
            $connection->getDatabasePlatform()
        );
    }

    public function createFromSchema(): Schema
    {
        $untypedTables = UntypedTables::find($this->connection);
        if ($untypedTables === []) {
            return $this->innerProvider->createFromSchema();
        }

        // Not table by table: Doctrine then sees fewer numbered columns, and a comparison would rebuild their tables
        $configuration = $this->connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(
            static function (string | AbstractAsset $asset) use ($filter, $untypedTables): bool {
                $name = $asset instanceof AbstractAsset ? $asset->getName() : $asset;

                return !isset($untypedTables[$name]) && $filter($asset);
            }
        );
        try {
            return $this->innerProvider->createFromSchema();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    public function createToSchema(Schema $fromSchema): Schema
    {
        return $this->innerProvider->createToSchema($fromSchema);
    }

    /**
     * @return string[]
     */
    public function getSqlDiffToMigrate(
        Schema $fromSchema,
        Schema $toSchema
    ): array {
        return $this->innerProvider->getSqlDiffToMigrate($fromSchema, $toSchema);
    }
}
