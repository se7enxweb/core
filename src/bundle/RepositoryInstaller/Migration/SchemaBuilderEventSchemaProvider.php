<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\SchemaProvider;
use Ibexa\Bundle\RepositoryInstaller\Event\Subscriber\BuildSchemaSubscriber;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Event\SchemaBuilderEvent;

/**
 * Bridges Doctrine Migrations' {@see SchemaProvider} to Ibexa's own legacy, event-driven schema
 * builder ({@see SchemaBuilderInterface}, backed by {@see SchemaBuilderEvent}
 * and every installed package's {@see BuildSchemaSubscriber}).
 *
 * Wired onto {@see IbexaOnlyDependencyFactory} so that
 * "ibexa:doctrine:migrations:diff" (and any other command that needs a target schema) can compare the live
 * database against the schema Ibexa's packages expect, without requiring a Doctrine ORM entity manager.
 *
 * {@see DiffSchemaAdapter} leaves out what the connected database cannot have.
 * {@see ForeignKeyCheck} stops a migration that would delete rows of other tables on SQLite.
 */
final class SchemaBuilderEventSchemaProvider implements SchemaProvider
{
    private SchemaBuilderInterface $schemaBuilder;

    private Connection $connection;

    public function __construct(
        SchemaBuilderInterface $schemaBuilder,
        Connection $connection
    ) {
        $this->schemaBuilder = $schemaBuilder;
        $this->connection = $connection;
    }

    public function createSchema(): Schema
    {
        $schema = (new DiffSchemaAdapter($this->connection))->adapt($this->schemaBuilder->buildSchema());
        (new ForeignKeyCheck($this->connection))->check($schema);

        return $schema;
    }
}
