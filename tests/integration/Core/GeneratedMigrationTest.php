<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\TypedTablesSchemaDiffProvider;
use Ibexa\Bundle\RepositoryInstaller\Migration\DiffSchemaAdapter;
use Ibexa\Bundle\RepositoryInstaller\Migration\SchemaBuilderEventSchemaProvider;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What "ibexa:doctrine:migrations:diff" generates for the database the suite runs on.
 */
#[CoversClass(SchemaBuilderEventSchemaProvider::class)]
#[CoversClass(DiffSchemaAdapter::class)]
final class GeneratedMigrationTest extends RepositoryTestCase
{
    private const array MIGRATIONS_TABLES = ['doctrine_migration_versions', 'ibexa_doctrine_migration_versions'];

    protected function setUp(): void
    {
        parent::setUp();

        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) !== null) {
            self::markTestSkipped('MongoDB has no tables a migration could change.');
        }
        if (NamesMiddleware::isUsedBy($this->getRawDatabaseConnection())) {
            self::markTestSkipped('The command stops on a database that Exponential uses too.');
        }
    }

    public function testNothingIsChangedInACompleteDatabase(): void
    {
        self::assertSame([], $this->generateMigration($this->readDatabase()));
    }

    /**
     * @param callable(Schema): void $changeDatabase
     */
    #[DataProvider('provideDifferences')]
    public function testADifferenceIsFound(
        callable $changeDatabase,
        string $expectedStatement
    ): void {
        $database = $this->readDatabase();
        $changeDatabase($database);

        self::assertMatchesRegularExpression($expectedStatement, implode("\n", $this->generateMigration($database)));
    }

    /**
     * @return iterable<string, array{callable(Schema): void, string}>
     */
    public static function provideDifferences(): iterable
    {
        yield 'missing table' => [
            static function (Schema $database): void {
                $database->dropTable('ibexa_content_bookmark');
            },
            '/CREATE TABLE \W?ibexa_content_bookmark\b/i',
        ];
        yield 'missing column' => [
            static function (Schema $database): void {
                $database->getTable('ibexa_content_type')->dropColumn('is_container');
            },
            '/ibexa_content_type\b.*\bis_container\b/i',
        ];
        yield 'missing index' => [
            static function (Schema $database): void {
                $database->getTable('ibexa_content_type')->dropIndex('ibexa_content_type_status');
            },
            '/INDEX \W?ibexa_content_type_status\b/i',
        ];
        yield 'missing index on the first characters of a text' => [
            static function (Schema $database): void {
                $database->getTable('ibexa_url')->dropIndex('ibexa_url_url');
            },
            '/INDEX \W?ibexa_url_url\b/i',
        ];
        yield 'shorter column' => [
            static function (Schema $database): void {
                $database->getTable('ibexa_content_type')->getColumn('identifier')->setLength(10);
            },
            '/ibexa_content_type\b.*\bidentifier\b/i',
        ];
        yield 'unknown table' => [
            static function (Schema $database): void {
                $database->createTable('extra')->addColumn('id', 'integer');
            },
            '/DROP TABLE (IF EXISTS )?\W?extra\b/i',
        ];
    }

    public function testASequenceThatNumbersNoColumnIsFound(): void
    {
        if (!$this->getRawDatabaseConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only PostgreSQL has sequences.');
        }

        $database = $this->readDatabase();
        $database->createSequence('extra_seq');

        self::assertSame(['DROP SEQUENCE extra_seq CASCADE'], $this->generateMigration($database));
    }

    /**
     * The tables are where "search_path" of the user or the database says.
     */
    public function testNothingIsChangedIfTheTablesAreNotInTheSchemaPublic(): void
    {
        $connection = $this->getRawDatabaseConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only PostgreSQL has a search path.');
        }

        // PostgreSQL creates no database in the transaction that the suite puts around each test, so these connections are new
        $databaseName = (string)$connection->getDatabase();
        $keepStaticConnections = StaticDriver::isKeepStaticConnections();
        StaticDriver::setKeepStaticConnections(false);
        $serverConnection = $this->connectTo($databaseName, $connection);
        try {
            $serverConnection->executeStatement('CREATE DATABASE generated_migration');
            $otherConnection = $this->connectTo('generated_migration', $connection);
            $otherConnection->executeStatement('CREATE SCHEMA site');
            $otherConnection->executeStatement('ALTER DATABASE generated_migration SET search_path TO site');
            // the search path is that of new connections
            $otherConnection->close();
            $schemaBuilder = $this->getIbexaTestCore()->getServiceByClassName(SchemaBuilderInterface::class);
            foreach ($schemaBuilder->buildSchema()->toSql($connection->getDatabasePlatform()) as $sql) {
                $otherConnection->executeStatement($sql);
            }

            $database = (new TypedTablesSchemaDiffProvider($otherConnection))->createFromSchema();

            self::assertSame([], $this->generateMigration($database, $otherConnection));
        } finally {
            if (isset($otherConnection)) {
                $otherConnection->close();
            }
            $serverConnection->executeStatement('DROP DATABASE IF EXISTS generated_migration');
            $serverConnection->close();
            StaticDriver::setKeepStaticConnections($keepStaticConnections);
        }
    }

    public function testNewContentStillGetsItsNumbersAfterAGeneratedMigration(): void
    {
        foreach ($this->generateMigration($this->readDatabase()) as $sql) {
            $this->getRawDatabaseConnection()->executeStatement($sql);
        }

        $contentTypeService = $this->getIbexaTestCore()->getContentTypeService();
        $fieldDefinition = $contentTypeService->newFieldDefinitionCreateStruct('name', 'ibexa_string');
        $createStruct = $contentTypeService->newContentTypeCreateStruct('after_generated_migration');
        $createStruct->mainLanguageCode = 'eng-GB';
        $createStruct->names = ['eng-GB' => 'After a generated migration'];
        $createStruct->addFieldDefinition($fieldDefinition);
        $draft = $contentTypeService->createContentType(
            $createStruct,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        );
        $contentTypeService->publishContentTypeDraft($draft);
        // a second version of the row
        $contentTypeService->createContentTypeDraft($contentTypeService->loadContentType($draft->id));

        $folder = $this->createFolder(['eng-GB' => 'After a generated migration']);
        $field = $folder->getField('name');

        self::assertGreaterThan(0, $draft->id);
        self::assertGreaterThan(0, $draft->getFieldDefinitions()->first()->id);
        self::assertNotNull($field);
        self::assertGreaterThan(0, $field->id);
    }

    private function connectTo(
        string $databaseName,
        Connection $connection
    ): Connection {
        $params = $connection->getParams();
        $params['dbname'] = $databaseName;

        return DriverManager::getConnection($params, $connection->getConfiguration());
    }

    private function readDatabase(): Schema
    {
        // as the command does it
        $database = (new TypedTablesSchemaDiffProvider($this->getRawDatabaseConnection()))->createFromSchema();
        foreach (self::MIGRATIONS_TABLES as $table) {
            if ($database->hasTable($table)) {
                $database->dropTable($table);
            }
        }

        return $database;
    }

    /**
     * @return list<string>
     */
    private function generateMigration(
        Schema $database,
        ?Connection $connection = null
    ): array {
        $connection ??= $this->getRawDatabaseConnection();
        $provider = new SchemaBuilderEventSchemaProvider(
            $this->getIbexaTestCore()->getServiceByClassName(SchemaBuilderInterface::class),
            $connection
        );

        return array_values($connection->getDatabasePlatform()->getAlterSchemaSQL(
            $connection->createSchemaManager()->createComparator()->compareSchemas($database, $provider->createSchema())
        ));
    }
}
