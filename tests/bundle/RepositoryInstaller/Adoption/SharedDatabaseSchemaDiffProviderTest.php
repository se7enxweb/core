<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SharedDatabaseSchemaDiffProvider;
use Ibexa\Bundle\RepositoryInstaller\Adoption\TypedTablesSchemaDiffProvider;
use Ibexa\Bundle\RepositoryInstaller\Adoption\UntypedTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SharedDatabaseSchemaDiffProvider::class)]
#[CoversClass(TypedTablesSchemaDiffProvider::class)]
#[CoversClass(UntypedTables::class)]
final class SharedDatabaseSchemaDiffProviderTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE item (id INTEGER PRIMARY KEY, name VARCHAR(10) NOT NULL)');
    }

    public function testTablesWithoutTypesAreLeftOut(): void
    {
        $this->connection->executeStatement('CREATE TABLE search_index (word, item_id INTEGER)');
        $provider = new SharedDatabaseSchemaDiffProvider($this->connection);

        $fromSchema = $provider->createFromSchema();
        self::assertSame(['item'], $this->getTableNames($fromSchema));

        $toSchema = $provider->createToSchema($fromSchema);
        $toSchema->createTable('setting')->addColumn('id', 'integer');
        $statements = $provider->getSqlDiffToMigrate($fromSchema, $toSchema);

        self::assertCount(1, $statements);
        self::assertStringStartsWith('CREATE TABLE setting', $statements[0]);
    }

    public function testOtherTablesAreReadAsIfThereWasNoTableWithoutTypes(): void
    {
        $expectedTable = $this->connection->createSchemaManager()->introspectSchema()->getTable('item');
        $this->connection->executeStatement('CREATE TABLE search_index (word, item_id INTEGER)');

        $table = (new SharedDatabaseSchemaDiffProvider($this->connection))->createFromSchema()->getTable('item');

        self::assertEquals($expectedTable->getColumns(), $table->getColumns());
        self::assertTrue($table->getColumn('id')->getAutoincrement());
    }

    public function testTheFilterOfTheProjectStays(): void
    {
        $this->connection->executeStatement('CREATE TABLE search_index (word, item_id INTEGER)');
        $this->connection->executeStatement('CREATE TABLE hidden (id INTEGER)');
        $filter = static fn ($name): bool => $name !== 'hidden';
        $this->connection->getConfiguration()->setSchemaAssetsFilter($filter);

        $schema = (new SharedDatabaseSchemaDiffProvider($this->connection))->createFromSchema();

        self::assertSame(['item'], $this->getTableNames($schema));
        self::assertSame($filter, $this->connection->getConfiguration()->getSchemaAssetsFilter());
    }

    public function testTablesWithoutTypesAreNeverDropped(): void
    {
        $this->connection->executeStatement('CREATE TABLE search_index (word, item_id INTEGER)');
        $provider = new SharedDatabaseSchemaDiffProvider($this->connection);
        $fromSchema = $provider->createFromSchema();

        self::assertSame([], $provider->getSqlDiffToMigrate($fromSchema, $provider->createToSchema($fromSchema)));

        $toSchema = $provider->createToSchema($fromSchema);
        $toSchema->dropTable('item');

        self::assertSame(
            ['DROP TABLE item'],
            str_replace('"', '', $provider->getSqlDiffToMigrate($fromSchema, $toSchema))
        );
    }

    public function testEveryTableIsReadWhenAllHaveTypes(): void
    {
        $this->connection->executeStatement('CREATE TABLE search_index (word VARCHAR(10), item_id INTEGER)');

        self::assertSame([], UntypedTables::find($this->connection));
        self::assertSame(
            ['item', 'search_index'],
            $this->getTableNames((new SharedDatabaseSchemaDiffProvider($this->connection))->createFromSchema())
        );
    }

    /**
     * @return string[]
     */
    private function getTableNames(Schema $schema): array
    {
        $names = array_map(
            static fn (Table $table): string => $table->getObjectName()->getUnqualifiedName()->getValue(),
            array_values($schema->getTables())
        );
        sort($names);

        return $names;
    }
}
