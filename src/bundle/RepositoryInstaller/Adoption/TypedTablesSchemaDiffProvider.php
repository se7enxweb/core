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

        $schemaManager = $this->connection->createSchemaManager();
        $tables = [];
        foreach ($schemaManager->introspectTableNames() as $name) {
            $table = $name->getUnqualifiedName()->getValue();
            if (!in_array($table, $untypedTables, true)) {
                $tables[] = $schemaManager->introspectTableByQuotedName($table);
            }
        }

        return new Schema($tables, [], $schemaManager->createSchemaConfig());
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
