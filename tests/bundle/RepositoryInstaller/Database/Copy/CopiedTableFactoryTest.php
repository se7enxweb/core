<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopiedTable;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopiedTableFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CopiedTableFactory::class)]
#[CoversClass(CopiedTable::class)]
final class CopiedTableFactoryTest extends TestCase
{
    public function testKnownTablesHaveTheTypesOfThePlatform(): void
    {
        $known = $this->createTable('ibexa_content', [
            $this->createColumn('id', Types::INTEGER, isNumbered: true),
            $this->createColumn('is_hidden', Types::BOOLEAN),
            $this->createColumn('name', Types::STRING, 255),
        ]);
        $source = $this->createTable('ibexa_content', [
            $this->createColumn('id', Types::BIGINT, isNumbered: true),
            $this->createColumn('is_hidden', Types::SMALLINT),
            $this->createColumn('name', Types::STRING, 300),
            $this->createColumn('of_the_project', Types::TEXT),
        ]);

        $table = $this->create($source, new MySQL84Platform(), new PostgreSQLPlatform(), $known);

        self::assertSame(['id', 'is_hidden', 'name', 'of_the_project'], $table->getColumnNames());
        self::assertSame('id', $table->getNumberedColumn());
        self::assertSame(
            // The old database may hold larger numbers and longer texts than a new one
            [Types::BIGINT, Types::BOOLEAN, Types::STRING, Types::TEXT],
            $this->getTypes($table)
        );
        self::assertSame(300, $this->getColumn($table, 2)->getLength());
    }

    public function testLongTextsHaveTheSizeOfANewInstallationOrMore(): void
    {
        $known = $this->createTable('ibexa_content', [
            $this->createColumn('id', Types::INTEGER),
            $this->createColumn('description', Types::TEXT, 65535),
            // As in the schema of the platform
            $this->createColumn('data', Types::TEXT, 0),
        ]);
        $sizes = [
            // SQLite tells no length, and on MySQL none is the largest type
            [new SQLitePlatform(), null, 65535],
            [new PostgreSQLPlatform(), null, 65535],
            [new MySQL84Platform(), null, null],
            [new MySQL84Platform(), 65535, 65535],
            [new MySQL84Platform(), 16777215, 16777215],
        ];
        foreach ($sizes as [$platform, $length, $expected]) {
            $source = $this->createTable('ibexa_content', [
                $this->createColumn('id', Types::INTEGER),
                $this->createColumn('description', Types::TEXT, $length),
                $this->createColumn('data', Types::TEXT, $length),
            ]);

            $table = $this->create($source, $platform, new MySQL84Platform(), $known);

            self::assertSame($expected, $this->getColumn($table, 1)->getLength());
            self::assertNull($this->getColumn($table, 2)->getLength());
        }
    }

    public function testLargestTypesOfSqlServerHaveNoLength(): void
    {
        $source = $this->createTable('of_the_project', [
            $this->createColumn('id', Types::INTEGER),
            $this->createColumn('body', Types::STRING, -1),
            $this->createColumn('data', Types::BINARY, -1),
        ]);

        $table = $this->create($source, new SQLServerPlatform(), new PostgreSQLPlatform());

        self::assertSame([Types::INTEGER, Types::TEXT, Types::BLOB], $this->getTypes($table));
        self::assertNull($this->getColumn($table, 1)->getLength());
    }

    /**
     * With the length of a new installation, so that a longer text is noticed before the server refuses it.
     */
    public function testSqlServerIndexesATextWithALength(): void
    {
        $source = Table::editor()
            ->setUnquotedName('ibexa_url_alias_ml')
            ->setColumns(
                $this->createColumn('id', Types::INTEGER),
                $this->createColumn('text', Types::TEXT),
                $this->createColumn('note', Types::TEXT)
            )
            ->addIndex(Index::editor()->setUnquotedName('text_id')->setUnquotedColumnNames('text', 'id')->create())
            ->create();

        $table = $this->create($source, new SQLitePlatform(), new SQLServerPlatform());

        self::assertSame([Types::INTEGER, Types::STRING, Types::TEXT], $this->getTypes($table));
        self::assertSame(840, $this->getColumn($table, 1)->getLength());
        self::assertSame(Types::TEXT, $this->create($source, new SQLitePlatform(), new PostgreSQLPlatform())->table->getColumn('text')->getTypeName());
    }

    /**
     * Exponential has the numbers 0 and 1 where the platform has booleans.
     */
    public function testExponentialKeepsItsNumbers(): void
    {
        $known = $this->createTable('ibexa_dfs_file', [
            $this->createColumn('id', Types::INTEGER),
            $this->createColumn('expired', Types::BOOLEAN),
        ]);
        $names = new ExponentialNames();
        $clusterTable = $this->createTable('ezdfsfile', [
            $this->createColumn('id', Types::INTEGER),
            $this->createColumn('expired', Types::BOOLEAN),
        ]);
        $extensionTable = $this->createTable('ezextension', [
            $this->createColumn('id', Types::INTEGER),
            $this->createColumn('is_set', Types::BOOLEAN),
        ]);

        foreach ([$clusterTable, $extensionTable] as $source) {
            $table = $this->create($source, new MySQL84Platform(), new PostgreSQLPlatform(), $known, $names);

            self::assertSame([Types::INTEGER, Types::SMALLINT], $this->getTypes($table));
        }
    }

    public function testSequenceOfExponentialBecomesACounter(): void
    {
        $source = $this->createTable('ezextension', [
            Column::editor()
                ->setUnquotedName('id')
                ->setTypeName(Types::INTEGER)
                ->setDefaultValue("nextval('ezextension_s'::regclass)")
                ->create(),
        ]);

        $table = $this->create($source, new PostgreSQLPlatform(), new MySQL84Platform());

        self::assertSame('id', $table->getNumberedColumn());
        self::assertNull($this->getColumn($table, 0)->getDefault());
    }

    public function testUnsignedNumbersGetMoreRoom(): void
    {
        $source = $this->createTable('project', [
            Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setUnsigned(true)->create(),
        ]);

        self::assertSame([Types::BIGINT], $this->getTypes(
            $this->create($source, new MySQL84Platform(), new PostgreSQLPlatform())
        ));
        self::assertTrue($this->getColumn($this->create($source, new MySQL84Platform(), new MySQL84Platform()), 0)->getUnsigned());
    }

    public function testDefaultTheNewDatabaseDoesNotKnowIsNamed(): void
    {
        $source = $this->createTable('project', [
            $this->createColumn('id', Types::INTEGER),
            Column::editor()
                ->setUnquotedName('created')
                ->setTypeName(Types::DATETIME_MUTABLE)
                ->setDefaultValue('now()')
                ->create(),
            Column::editor()->setUnquotedName('state')->setTypeName(Types::INTEGER)->setDefaultValue('3')->create(),
        ]);
        $factory = $this->createFactory(new PostgreSQLPlatform(), new MySQL84Platform());

        $table = $factory->create($source);

        self::assertNull($this->getColumn($table, 1)->getDefault());
        self::assertSame('3', $this->getColumn($table, 2)->getDefault());
        self::assertSame(['The column project.created has no default value in the new database.'], $factory->getNotes());
    }

    public function testIndexesHaveTheirOwnNamesInTheWholeDatabase(): void
    {
        $columns = [$this->createColumn('id', Types::INTEGER), $this->createColumn('name', Types::STRING, 255)];
        $index = Index::editor()->setUnquotedName('name')->setUnquotedColumnNames('name')->create();
        $factory = $this->createFactory(new MySQL84Platform(), new PostgreSQLPlatform());

        $names = [];
        foreach (['first', 'second'] as $name) {
            $table = $factory->create($this->createTable($name, $columns, [$index]));
            self::assertCount(1, $table->indexes);
            $names[] = $table->indexes[0]->getObjectName()->getIdentifier()->getValue();
        }

        self::assertSame(['name', 'second_name'], $names);
    }

    public function testUniqueIndexIsMadeWithTheTableAndLongTextsAreIndexedInPart(): void
    {
        $source = $this->createTable(
            'project',
            [$this->createColumn('id', Types::INTEGER), $this->createColumn('body', Types::TEXT)],
            [
                Index::editor()->setUnquotedName('body')->setUnquotedColumnNames('body', 'id')->create(),
                Index::editor()
                    ->setUnquotedName('only_one')
                    ->setUnquotedColumnNames('id', 'body')
                    ->setType(IndexType::UNIQUE)
                    ->create(),
            ]
        );

        $table = $this->create($source, new PostgreSQLPlatform(), new MySQL84Platform());

        self::assertTrue($table->table->hasIndex('only_one'));
        self::assertCount(1, $table->indexes);
        self::assertSame(191, $table->indexes[0]->getIndexedColumns()[0]->getLength());
        self::assertNull($table->indexes[0]->getIndexedColumns()[1]->getLength());
    }

    public function testSqliteGetsForeignKeysAndTheirIndexesWithTheTable(): void
    {
        $index = Index::editor()->setUnquotedName('parent')->setUnquotedColumnNames('parent_id')->create();
        $source = $this->createTable(
            'child',
            [$this->createColumn('id', Types::INTEGER), $this->createColumn('parent_id', Types::INTEGER)],
            [$index]
        )->edit()->setForeignKeyConstraints(
            ForeignKeyConstraint::editor()
                ->setUnquotedName('child_parent')
                ->setUnquotedReferencingColumnNames('parent_id')
                ->setUnquotedReferencedTableName('project')
                ->setUnquotedReferencedColumnNames('id')
                ->create()
        )->create();

        $table = $this->create($source, new MySQL84Platform(), new SQLitePlatform());

        self::assertCount(1, $table->table->getForeignKeys());
        // The key and the one index, and none that Doctrine added
        self::assertCount(2, $table->table->getIndexes());
        self::assertSame([], $table->indexes);
        self::assertSame([], $table->foreignKeys);

        $table = $this->create($source, new MySQL84Platform(), new PostgreSQLPlatform());

        self::assertCount(1, $table->foreignKeys);
        self::assertCount(1, $table->indexes);
    }

    /**
     * The platform makes its tables without the rule for an update on SQL Server, which allows it for some keys only.
     */
    public function testRuleForAnUpdateComesBackFromSqlServer(): void
    {
        $known = $this->createChildTable(ReferentialAction::CASCADE);
        $source = $this->createChildTable(ReferentialAction::NO_ACTION);

        $table = $this->create($source, new SQLServerPlatform(), new PostgreSQLPlatform(), $known);
        self::assertSame(ReferentialAction::CASCADE, $table->foreignKeys[0]->getOnUpdateAction());

        // Another database would have the rule if it was not removed on purpose
        $table = $this->create($source, new MySQL84Platform(), new PostgreSQLPlatform(), $known);
        self::assertSame(ReferentialAction::NO_ACTION, $table->foreignKeys[0]->getOnUpdateAction());

        // A table of the project
        $factory = $this->createFactory(new PostgreSQLPlatform(), new SQLServerPlatform());
        $factory->create($known);
        self::assertSame(
            ['The foreign key from child to project has no rule for changed ids in the new database.'],
            $factory->getNotes()
        );
    }

    private function createChildTable(ReferentialAction $onUpdate): Table
    {
        return $this->createTable(
            'child',
            [$this->createColumn('id', Types::INTEGER), $this->createColumn('parent_id', Types::INTEGER)]
        )->edit()->setForeignKeyConstraints(
            ForeignKeyConstraint::editor()
                ->setUnquotedName('child_parent')
                ->setUnquotedReferencingColumnNames('parent_id')
                ->setUnquotedReferencedTableName('project')
                ->setUnquotedReferencedColumnNames('id')
                ->setOnUpdateAction($onUpdate)
                ->create()
        )->create();
    }

    private function create(
        Table $source,
        AbstractPlatform $sourcePlatform,
        AbstractPlatform $targetPlatform,
        ?Table $known = null,
        ?ExponentialNames $names = null
    ): CopiedTable {
        return $this->createFactory($sourcePlatform, $targetPlatform, $known, $names)->create($source);
    }

    private function createFactory(
        AbstractPlatform $source,
        AbstractPlatform $target,
        ?Table $known = null,
        ?ExponentialNames $names = null
    ): CopiedTableFactory {
        return new CopiedTableFactory($source, $target, new Schema($known === null ? [] : [$known]), false, $names);
    }

    /**
     * @param non-empty-string $name
     * @param non-empty-list<Column> $columns the first one is the key
     * @param list<Index> $indexes
     */
    private function createTable(
        string $name,
        array $columns,
        array $indexes = []
    ): Table {
        return Table::editor()
            ->setUnquotedName($name)
            ->setColumns(...$columns)
            ->setIndexes(...$indexes)
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
    }

    /**
     * @param non-empty-string $name
     */
    private function createColumn(
        string $name,
        string $type,
        ?int $length = null,
        bool $isNumbered = false
    ): Column {
        return Column::editor()
            ->setUnquotedName($name)
            ->setTypeName($type)
            ->setLength($length)
            ->setAutoincrement($isNumbered)
            ->create();
    }

    /**
     * @return list<string>
     */
    private function getTypes(CopiedTable $table): array
    {
        return array_map(static fn (Column $column): string => $column->getTypeName(), array_values($table->table->getColumns()));
    }

    private function getColumn(
        CopiedTable $table,
        int $position
    ): Column {
        return array_values($table->table->getColumns())[$position];
    }
}
