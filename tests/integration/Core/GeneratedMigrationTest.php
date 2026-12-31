<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\PostConnectEventListener;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Events;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Migration\SchemaBuilderEventSchemaProvider;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;

/**
 * What "ibexa:doctrine:migrations:diff" generates for the database the suite runs on.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\SchemaBuilderEventSchemaProvider
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\DiffSchemaAdapter
 */
final class GeneratedMigrationTest extends RepositoryTestCase
{
    private const MIGRATIONS_TABLES = ['doctrine_migration_versions', 'ibexa_doctrine_migration_versions'];

    public function testNothingIsChangedInACompleteDatabase(): void
    {
        self::assertSame([], $this->generateMigration($this->readDatabase()));
    }

    /**
     * @dataProvider provideDifferences
     *
     * @param callable(Schema): void $changeDatabase
     */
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
                $database->dropTable('ezcontentbrowsebookmark');
            },
            '/CREATE TABLE ezcontentbrowsebookmark\b/',
        ];
        yield 'missing column' => [
            static function (Schema $database): void {
                $database->getTable('ezcontentclass')->dropColumn('is_container');
            },
            '/ezcontentclass\b.*\bis_container\b/',
        ];
        yield 'missing index' => [
            static function (Schema $database): void {
                $database->getTable('ezcontentclass')->dropIndex('ezcontentclass_version');
            },
            '/INDEX ezcontentclass_version\b/',
        ];
        yield 'missing index on the first characters of a text' => [
            static function (Schema $database): void {
                $database->getTable('ezurl')->dropIndex('ezurl_url');
            },
            '/INDEX ezurl_url\b/',
        ];
        yield 'shorter column' => [
            static function (Schema $database): void {
                $database->getTable('ezcontentclass')->getColumn('identifier')->setLength(10);
            },
            '/ezcontentclass\b.*\bidentifier\b/',
        ];
        yield 'unknown table' => [
            static function (Schema $database): void {
                $database->createTable('extra')->addColumn('id', 'integer');
            },
            '/DROP TABLE (IF EXISTS )?extra\b/',
        ];
    }

    public function testASequenceThatNumbersNoColumnIsFound(): void
    {
        if (!$this->getIbexaTestCore()->getDoctrineConnection()->getDatabasePlatform() instanceof PostgreSqlPlatform) {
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
        $connection = $this->getIbexaTestCore()->getDoctrineConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSqlPlatform) {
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

            $database = $otherConnection->getSchemaManager()->createSchema();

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
            $this->getIbexaTestCore()->getDoctrineConnection()->executeStatement($sql);
        }

        $contentTypeService = $this->getIbexaTestCore()->getContentTypeService();
        $fieldDefinition = $contentTypeService->newFieldDefinitionCreateStruct('name', 'ezstring');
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
        unset($params['url']);
        $params['dbname'] = $databaseName;

        // the suite opens a transaction on every new connection
        $eventManager = clone $connection->getEventManager();
        foreach ($eventManager->getListeners(Events::postConnect) as $listener) {
            if ($listener instanceof PostConnectEventListener) {
                $eventManager->removeEventListener(Events::postConnect, $listener);
            }
        }

        return DriverManager::getConnection($params, $connection->getConfiguration(), $eventManager);
    }

    private function readDatabase(): Schema
    {
        $database = $this->getIbexaTestCore()->getDoctrineConnection()->getSchemaManager()->createSchema();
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
        $connection = $connection ?? $this->getIbexaTestCore()->getDoctrineConnection();
        $provider = new SchemaBuilderEventSchemaProvider(
            $this->getIbexaTestCore()->getServiceByClassName(SchemaBuilderInterface::class),
            $connection
        );

        return array_values(
            (new Comparator())->compare($database, $provider->createSchema())->toSql($connection->getDatabasePlatform())
        );
    }
}
