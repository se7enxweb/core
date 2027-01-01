<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\AdoptionPlan;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\SiteCollationReaderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\TableCollation;
use Ibexa\Contracts\DoctrineSchema\Database\DefaultTableOptions;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaAdopter::class)]
#[CoversClass(AdoptionPlan::class)]
final class SchemaAdopterTest extends TestCase
{
    private Connection $connection;

    private SchemaAdopter $adopter;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            "CREATE TABLE item (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(10) DEFAULT '' NOT NULL, extra VARCHAR(10))"
        );
        $this->connection->executeStatement('CREATE INDEX item_by_name ON item (name, extra)');
        $this->connection->executeStatement("INSERT INTO item (name, extra) VALUES ('one', 'kept')");
        // A table of other software, with a column that has no type, as SQLite allows
        $this->connection->executeStatement('CREATE TABLE search_index (word, item_id INTEGER)');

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

    public function testColumnsWithoutTypeAreFoundInTablesOfThePlatform(): void
    {
        self::assertSame([], $this->adopter->findUntypedColumns());

        $this->connection->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, name, value)');

        self::assertSame(['setting.name', 'setting.value'], $this->adopter->findUntypedColumns());
    }

    public function testColumnsWithoutTypeHaveTheNamesOfExponential(): void
    {
        $this->connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER PRIMARY KEY, name)');
        $schema = new Schema();
        $schema->createTable('ibexa_content')->addColumn('id', 'integer');
        $builder = $this->createMock(SchemaBuilderInterface::class);
        $builder->method('buildSchema')->willReturn($schema);

        self::assertSame(
            ['ezcontentobject.name'],
            (new SchemaAdopter($this->connection, $builder, new ExponentialNames()))->findUntypedColumns()
        );
    }

    public function testPlanListsWhatIsMissing(): void
    {
        $plan = $this->adopter->plan();

        self::assertFalse($plan->isEmpty());
        self::assertSame(['setting'], array_keys($plan->getTables()));
        self::assertCount(1, $plan->getColumns());
        self::assertSame('hidden', $plan->getColumns()[0]['column']->getObjectName()->toString());
        // "item_name" is covered by the longer "item_by_name"
        self::assertCount(1, $plan->getIndexes());
        self::assertSame('item_hidden', $plan->getIndexes()[0]['index']->getObjectName()->toString());
    }

    /**
     * A "schema_filter" of the project hides the tables from Doctrine.
     */
    public function testPlanKnowsTheTablesTheProjectHides(): void
    {
        $this->connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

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
        self::assertTrue($this->connection->createSchemaManager()->tableExists('setting'));
    }

    public function testStatementsHaveTheNamesOfExponential(): void
    {
        $schema = new Schema();
        $schema->createTable('ibexa_content')->addColumn('id', 'integer');
        $builder = $this->createMock(SchemaBuilderInterface::class);
        $builder->method('buildSchema')->willReturn($schema);
        $adopter = new SchemaAdopter($this->connection, $builder, new ExponentialNames());

        $statements = $adopter->getSql($adopter->plan());

        self::assertCount(1, $statements);
        self::assertStringContainsString('ezcontentobject', $statements[0]);
        self::assertStringNotContainsString('ibexa_content', $statements[0]);
    }

    public function testNothingIsLeftAfterApply(): void
    {
        $this->adopter->apply($this->adopter->plan());

        $plan = $this->adopter->plan();

        self::assertTrue($plan->isEmpty());
        self::assertSame([], $this->adopter->getSql($plan));
    }

    public function testNewTablesFollowTheCollationOfTheContent(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('ibexa_content_name');
        $table->addColumn('name', 'string', ['length' => 10]);
        foreach (DefaultTableOptions::AS_ARRAY as $option => $value) {
            $table->addOption($option, $value);
        }
        $plan = new AdoptionPlan();
        $plan->addTable($table);

        $adopter = $this->createMySqlAdopter(new TableCollation('utf8mb4', 'utf8mb4_general_ci'));
        self::assertStringContainsString('utf8mb4_general_ci', $adopter->getSql($plan)[0]);
        self::assertStringNotContainsString('utf8mb4_unicode_520_ci', $adopter->getSql($plan)[0]);
        self::assertStringContainsString('utf8mb4_unicode_520_ci', (string)$adopter->getCollationNotice($plan));

        $adopter = $this->createMySqlAdopter(null);
        self::assertStringContainsString('utf8mb4_unicode_520_ci', $adopter->getSql($plan)[0]);
        self::assertNull($adopter->getCollationNotice($plan));
    }

    /**
     * Projects write the option as "collation" or, as in older versions of Doctrine, as "collate".
     */
    public function testNewTablesNameOnlyTheCollationOfTheContent(): void
    {
        $table = (new Schema())->createTable('ibexa_content_name');
        $table->addColumn('name', 'string', ['length' => 10]);
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');
        $plan = new AdoptionPlan();
        $plan->addTable($table);

        $adopter = $this->createMySqlAdopter(new TableCollation('utf8mb4', 'utf8mb4_general_ci'));
        $statement = $adopter->getSql($plan)[0];

        self::assertSame(1, preg_match_all('/utf8mb4_\w+/', $statement, $collations));
        self::assertSame([['utf8mb4_general_ci']], $collations);
        self::assertStringContainsString('utf8mb4_unicode_ci', (string)$adopter->getCollationNotice($plan));
    }

    private function createMySqlAdopter(?TableCollation $siteCollation): SchemaAdopter
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $reader = self::createStub(SiteCollationReaderInterface::class);
        $reader->method('read')->willReturn($siteCollation);

        return new SchemaAdopter(
            $connection,
            self::createStub(SchemaBuilderInterface::class),
            new ExponentialNames(),
            $reader
        );
    }
}
