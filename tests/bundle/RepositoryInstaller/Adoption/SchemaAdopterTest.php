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
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter
 * @covers \Ibexa\Bundle\RepositoryInstaller\Adoption\AdoptionPlan
 * @covers \Ibexa\Bundle\RepositoryInstaller\Adoption\ForeignColumnTypes
 */
final class SchemaAdopterTest extends TestCase
{
    private Connection $connection;

    private SchemaAdopter $adopter;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        // The column "extra" has no type, as SQLite allows
        $this->connection->executeStatement(
            "CREATE TABLE item (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(10) DEFAULT '' NOT NULL, extra)"
        );
        $this->connection->executeStatement('CREATE INDEX item_by_name ON item (name, extra)');
        $this->connection->executeStatement("INSERT INTO item (name, extra) VALUES ('one', 'kept')");

        $schema = new Schema();
        $item = $schema->createTable('item');
        $item->addColumn('id', 'integer', ['autoincrement' => true]);
        $item->addColumn('name', 'string', ['length' => 10, 'default' => '']);
        $item->addColumn('hidden', 'boolean', ['default' => false]);
        $item->addColumn('required', 'integer');
        $item->setPrimaryKey(['id']);
        $item->addIndex(['name'], 'item_name');
        $item->addIndex(['hidden'], 'item_hidden');
        $item->addUniqueIndex(['name'], 'item_unique_name');
        $setting = $schema->createTable('setting');
        $setting->addColumn('id', 'integer', ['autoincrement' => true]);
        $setting->setPrimaryKey(['id']);

        $builder = $this->createMock(SchemaBuilderInterface::class);
        $builder->method('buildSchema')->willReturn($schema);
        $this->adopter = new SchemaAdopter($this->connection, $builder);
    }

    public function testPlanListsWhatIsMissing(): void
    {
        $plan = $this->adopter->plan();

        self::assertFalse($plan->isEmpty());
        self::assertSame(['setting'], array_keys($plan->getTables()));
        self::assertCount(1, $plan->getColumns());
        self::assertSame('hidden', $plan->getColumns()[0]['column']->getName());
        // "item_name" is covered by the longer "item_by_name"
        self::assertCount(1, $plan->getIndexes());
        self::assertSame('item_hidden', $plan->getIndexes()[0]['index']->getName());
    }

    /**
     * A "schema_filter" of the project hides the tables from Doctrine.
     */
    public function testPlanKnowsTheTablesTheProjectHides(): void
    {
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static function (): bool {
            return false;
        });

        self::assertSame(['setting'], array_keys($this->adopter->plan()->getTables()));
    }

    public function testPlanReportsWhatIsNotAdded(): void
    {
        self::assertSame(
            ['required', 'item_unique_name'],
            array_column($this->adopter->plan()->getDifferences(), 'name')
        );
    }

    public function testApplyKeepsRowsAndTheirInsertStatements(): void
    {
        $this->adopter->apply($this->adopter->plan());
        $this->connection->executeStatement("INSERT INTO item (name, extra) VALUES ('two', 'x')");

        self::assertEquals(
            [['name' => 'one', 'extra' => 'kept', 'hidden' => 0], ['name' => 'two', 'extra' => 'x', 'hidden' => 0]],
            $this->connection->fetchAllAssociative('SELECT name, extra, hidden FROM item ORDER BY id')
        );
        self::assertTrue($this->connection->getSchemaManager()->tablesExist(['setting']));
    }

    public function testNothingIsLeftAfterApply(): void
    {
        $this->adopter->apply($this->adopter->plan());

        $plan = $this->adopter->plan();

        self::assertTrue($plan->isEmpty());
        self::assertSame([], $this->adopter->getSql($plan));
    }
}
