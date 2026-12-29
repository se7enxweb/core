<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\LazySchemaDiffProvider;
use Doctrine\Migrations\Provider\SchemaDiffProvider;

/**
 * Reads the schema for the migrations when one of them needs it, from a database other software shares.
 */
final class SharedDatabaseSchemaDiffProvider implements SchemaDiffProvider
{
    private ?SchemaDiffProvider $innerProvider = null;

    public function __construct(
        private readonly Connection $connection
    ) {}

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
        return $this->innerProvider ??= new LazySchemaDiffProvider(new TypedTablesSchemaDiffProvider($this->connection));
    }
}
