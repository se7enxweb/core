<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema as DoctrineSchema;
use Ibexa\Bundle\RepositoryInstaller\Event\Subscriber\BuildSchemaSubscriber;
use Ibexa\Contracts\DoctrineSchema\Exception\InvalidConfigurationException;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\DoctrineSchema\Builder\SchemaBuilder;
use Ibexa\DoctrineSchema\Database\DbPlatform\PostgreSqlDbPlatform;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Database\DbPlatformFactory;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Legacy database Schema Importer for database integration tests.
 *
 * @uses \Ibexa\DoctrineSchema\Builder\SchemaBuilder
 *
 * @internal For internal use by the Repository test cases.
 */
final class LegacySchemaImporter
{
    /** @var Connection */
    private $connection;

    /** @var array<string, mixed> */
    private array $defaultTableOptions;

    /**
     * @param array<string, mixed> $defaultTableOptions
     * @param (Closure(): MongoDbImporter)|null $mongoDbImporter used when the connection is one to MongoDB
     */
    public function __construct(
        Connection $connection,
        array $defaultTableOptions,
        private readonly ?Closure $mongoDbImporter = null
    ) {
        $this->connection = $connection;
        $this->defaultTableOptions = $defaultTableOptions;
    }

    /**
     * Import database schema from Doctrine Schema Yaml configuration file.
     *
     * @param string $schemaFilePath Yaml schema configuration file path
     */
    public function importSchema(string $schemaFilePath): void
    {
        if (!file_exists($schemaFilePath)) {
            throw new RuntimeException("The schema file path {$schemaFilePath} does not exist");
        }
        if ($this->mongoDbImporter !== null && ConnectionProvider::isMongoDb($this->connection)) {
            // The collections of all packages are known to the services, the file is not needed
            ($this->mongoDbImporter)()->importSchema();

            return;
        }

        // Tests have to generate the same DDL an installation does, so the schema is built
        // the way an installation builds it: by the schema builder, with core's subscriber.
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new BuildSchemaSubscriber($schemaFilePath));
        $schemaBuilder = new SchemaBuilder($eventDispatcher, new SchemaImporter(), $this->defaultTableOptions);
        try {
            $databasePlatform = $this->getIbexaDatabasePlatform();
            $schema = $schemaBuilder->buildSchema();
            $statements = array_merge(
                $this->getDropSqlStatementsForExistingSchema(
                    $schema,
                    $databasePlatform,
                    $this->connection
                ),
                // generate schema DDL queries
                $schema->toSql($databasePlatform)
            );

            foreach ($statements as $statement) {
                $this->connection->executeStatement($statement);
            }
        } catch (InvalidConfigurationException $e) {
            throw new RuntimeException($e->getMessage(), 1, $e);
        }
    }

    /**
     * @return string[]
     */
    private function getDropSqlStatementsForExistingSchema(
        DoctrineSchema $newSchema,
        AbstractPlatform $databasePlatform,
        Connection $connection
    ): array {
        // This test bootstrap re-imports schema against a database that may
        // already have it from a previous test class.
        $existingSchema = $connection->createSchemaManager()->introspectSchema();

        $statements = [];
        // reverse table order for clean-up (due to FKs)
        $tables = array_reverse($newSchema->getTables());
        // cleanup pre-existing database
        foreach ($tables as $table) {
            if ($existingSchema->hasTable($table->getName())) {
                // Oracle refuses to drop a table that others point to, whatever the order
                $statements[] = $databasePlatform instanceof OraclePlatform
                    ? 'DROP TABLE ' . $table->getName() . ' CASCADE CONSTRAINTS PURGE'
                    : $databasePlatform->getDropTableSQL($table->getName());
            }
        }

        return $statements;
    }

    private function getIbexaDatabasePlatform(): AbstractPlatform
    {
        $driverName = $this->connection->getParams()['driver'] ?? '';

        return (new DbPlatformFactory([new SqliteDbPlatform(), new PostgreSqlDbPlatform()]))
            ->createDatabasePlatformFromDriverName($driverName)
            ?? $this->connection->getDatabasePlatform();
    }
}
